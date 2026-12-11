<?php

declare(strict_types=1);

namespace Survos\ErrandBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\ErrandBundle\Messenger\ErrandSerializer;
use Survos\ErrandContracts\Asr\TranscribeAudio;
use Survos\ErrandContracts\Asr\TranscribeParams;
use Survos\ErrandContracts\InputRef;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class ErrandSerializerTest extends TestCase
{
    public function testPlainJsonAndIdentityHeaders(): void
    {
        $errand = TranscribeAudio::create(new InputRef('https://example.org/a.mp3', 'sha1:abc'), new TranscribeParams(), 'jardinado', 'jardinado', 'ref-1');
        $serializer = new ErrandSerializer();
        $encoded = $serializer->encode(new Envelope($errand, [new MessageIdStamp('errand.asr.transcribe.'.$errand->key), new CorrelationStamp('ref-1'), new ReceivedStamp('x')]));

        self::assertSame('errand.asr.transcribe.v1', $encoded['headers']['type']);
        self::assertSame('application/json', $encoded['headers']['Content-Type']);
        self::assertSame('errand.asr.transcribe.'.$errand->key, $encoded['headers']['message_id']);
        self::assertSame('ref-1', $encoded['headers']['correlation_id']);
        self::assertStringNotContainsString('Survos\\', $encoded['body'].json_encode($encoded['headers']), 'no PHP class names on the wire');

        $decoded = $serializer->decode($encoded);
        self::assertEquals($errand, $decoded->getMessage());
        self::assertSame('ref-1', $decoded->last(CorrelationStamp::class)?->getId());
    }

    public function testWithoutTypeHeaderTheBodyDecides(): void
    {
        $errand = TranscribeAudio::create(new InputRef('https://example.org/a.mp3'), new TranscribeParams(), 'jardinado', 'jardinado');
        $serializer = new ErrandSerializer();
        $encoded = $serializer->encode(new Envelope($errand));

        self::assertEquals($errand, $serializer->decode(['body' => $encoded['body']])->getMessage());
    }

    public function testGarbageIsADecodingFailure(): void
    {
        $this->expectException(MessageDecodingFailedException::class);
        new ErrandSerializer()->decode(['body' => '{"type":"errand.asr.transcribe","schema_version":1}', 'headers' => []]);
    }
}
