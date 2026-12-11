<?php

declare(strict_types=1);

namespace Survos\ErrandBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\ErrandBundle\SurvosErrandBundle;
use Survos\ErrandContracts\Asr\TranscribeAudio;
use Survos\ErrandContracts\Reply;

final class MessengerConfigTest extends TestCase
{
    private const array DEFAULTS = ['dsn' => 'phpamqplib://u:p@h:5672/survos-services-prod', 'send' => true, 'outbox' => null, 'receive_replies' => true, 'reply_inbox' => false, 'serve' => [], 'auto_setup' => false];

    public function testClientSendsErrandsAndReceivesItsReplies(): void
    {
        $config = SurvosErrandBundle::messengerConfig(['app' => 'jardinado', 'outbox' => 'doctrine://default?queue_name=errand_outbox', 'reply_inbox' => true] + self::DEFAULTS);

        self::assertSame(['errand_tasks', 'errand_replies_in'], array_keys($config['transports']));
        self::assertSame('phpamqplib://u:p@h:5672/survos-services-prod/survos.tasks.v1', $config['transports']['errand_tasks']['dsn']);
        self::assertSame('doctrine://default?queue_name=errand_outbox', $config['transports']['errand_tasks']['outbox']);
        self::assertSame(['binding_keys' => ['jardinado']], $config['transports']['errand_replies_in']['options']['queues']['replies.jardinado']);
        self::assertTrue($config['transports']['errand_replies_in']['inbox']['enabled']);
        self::assertSame([TranscribeAudio::class => 'errand_tasks'], $config['routing']);
    }

    public function testWorkerServesQueuesOneAtATimeAndSendsReplies(): void
    {
        $config = SurvosErrandBundle::messengerConfig(['app' => 'omen', 'send' => false, 'receive_replies' => false, 'serve' => ['tasks.asr']] + self::DEFAULTS);

        self::assertSame(['tasks.asr', 'errand_replies'], array_keys($config['transports']));
        $asr = $config['transports']['tasks.asr'];
        self::assertSame(1, $asr['options']['prefetch_count']);
        self::assertSame(0, $asr['retry_strategy']['max_retries']);
        self::assertSame(['enabled' => false], $asr['options']['delay']);
        self::assertSame('quorum', $asr['options']['queues']['tasks.asr']['arguments']['x-queue-type']);
        self::assertSame('survos.tasks.v1.dlx', $asr['options']['queues']['tasks.asr']['arguments']['x-dead-letter-exchange']);
        self::assertSame([Reply::class => 'errand_replies'], $config['routing']);
    }
}
