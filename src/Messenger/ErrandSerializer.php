<?php

declare(strict_types=1);

namespace Survos\ErrandBundle\Messenger;

use Survos\ErrandContracts\Errands;
use Survos\ErrandContracts\Headers;
use Survos\ErrandContracts\Wire\WireCodec;
use Survos\ErrandContracts\WireShape;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Transport\Serialization\IdentityStampHeaderMapper;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;

/**
 * Encodes errands and replies as their plain-JSON wire form (survos/errand-contracts), with no PHP class
 * or stamp in the bytes: the body is WireCodec's JSON, the headers are `type` ("errand.reply.v1"),
 * Content-Type and the identity headers message_id, correlation_id and causation_id.
 *
 * Errand queues never retry through the broker (max_retries 0), so unlike InteropSerializer this keeps no
 * stamps for redelivery. A body that does not decode is refused with MessageDecodingFailedException; the
 * queue dead-letters it.
 */
final class ErrandSerializer implements SerializerInterface
{
    /** @param iterable<StampHeaderMapperInterface> $stampHeaderMappers */
    public function __construct(
        private readonly WireCodec $codec = new WireCodec(),
        private readonly iterable $stampHeaderMappers = [new IdentityStampHeaderMapper()],
    ) {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $body = $encodedEnvelope['body'] ?? null;
        $headers = \is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : [];
        if (!\is_string($body)) {
            throw new MessageDecodingFailedException('Encoded envelope has no body.');
        }

        try {
            $type = $headers[Headers::TYPE] ?? null;
            $class = \is_string($type) ? Errands::classForHeader($type) : null;
            $message = null !== $class ? $this->codec->decodeAs($body, $class) : $this->codec->decode($body);
        } catch (\InvalidArgumentException $e) {
            throw new MessageDecodingFailedException('Not a valid errand message: '.$e->getMessage(), 0, $e);
        }

        $stamps = [];
        foreach ($this->stampHeaderMappers as $mapper) {
            foreach ($mapper->toStamps($headers) as $stamp) {
                if (!$stamp instanceof NonSendableStampInterface) {
                    $stamps[] = $stamp;
                }
            }
        }

        return new Envelope($message, $stamps);
    }

    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        $headers = [
            Headers::TYPE => WireShape::of($message::class)->header(),
            Headers::CONTENT_TYPE => 'application/json',
        ];
        $sendable = $envelope->withoutStampsOfType(NonSendableStampInterface::class);
        foreach ($this->stampHeaderMappers as $mapper) {
            $headers += $mapper->toHeaders($sendable);
        }

        return ['body' => $this->codec->encode($message), 'headers' => $headers];
    }
}
