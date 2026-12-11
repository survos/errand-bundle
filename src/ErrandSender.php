<?php

declare(strict_types=1);

namespace Survos\ErrandBundle;

use Jwage\PhpAmqpLibMessengerBundle\Transport\AmqpStamp;
use Survos\ErrandContracts\Capability;
use Survos\ErrandContracts\Errand;
use Survos\ErrandContracts\Headers;
use Survos\ErrandContracts\Reply;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;

/**
 * Dispatches errands and replies with the stamps the shared queues rely on: a deterministic message_id
 * (so a resent errand and a duplicate reply are recognisably the same), the client's ref as correlation_id,
 * and the AMQP routing key (the capability for an errand, the client app for a reply).
 *
 * Dispatched inside the app's transaction, an errand goes through the transport's outbox when one is
 * configured (survos_errand.outbox), so it leaves only if the transaction commits.
 */
final class ErrandSender
{
    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * @param string|null $nonce makes the message_id differ from an earlier send, so the new reply is not dropped
     *                           as a duplicate: give one to retry after a `failed` reply (checkpoints are kept).
     *                           A forced redo (errand->force) always gets one, by default the current time.
     */
    public function send(Errand $errand, ?string $nonce = null): Envelope
    {
        $messageId = Headers::taskMessageId($errand, $nonce ?? ($errand->force() ? (string) time() : null));
        $ref = $errand->ref();

        return $this->bus->dispatch($errand, [
            new MessageIdStamp($messageId),
            new CorrelationStamp($ref ?? $messageId),
            new AmqpStamp($errand->capability(), self::attributes($messageId)),
        ]);
    }

    /**
     * Sends the reply to a task, to replies.<reply_to>. Its message_id derives from the task's, so sending
     * it twice (a worker crash between reply and ack) is harmless: the client's inbox drops the second.
     */
    public function reply(Reply $reply, string $replyTo, Envelope $task): Envelope
    {
        // A sender that left out the message_id header (a hand-rolled client) still gets a deterministic reply id.
        $taskId = $task->last(MessageIdStamp::class)?->getId()
            ?? ($task->getMessage() instanceof Errand ? Headers::taskMessageId($task->getMessage()) : null)
            ?? throw new \LogicException('The task envelope has no message_id; cannot derive the reply id.');
        $messageId = Headers::replyMessageId($taskId);

        return $this->bus->dispatch($reply, [
            new MessageIdStamp($messageId),
            new CausationStamp($taskId),
            new CorrelationStamp($task->last(CorrelationStamp::class)?->getId() ?? $reply->ref ?? $taskId),
            new AmqpStamp($replyTo, self::attributes($messageId)),
        ]);
    }

    /** The queue an app's replies arrive on. */
    public static function repliesQueue(string $app): string
    {
        return Capability::repliesQueue($app);
    }

    /** @return array<string, mixed> */
    private static function attributes(string $messageId): array
    {
        return ['message_id' => $messageId, 'content_type' => 'application/json', 'delivery_mode' => 2];
    }
}
