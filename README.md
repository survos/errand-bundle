# survos/errand-bundle

Send **errands** (bulk tasks: transcribe an interview, voice a script, OCR a scan) to the shared capability
queues, receive their replies, or serve a capability queue as an edge worker. Wire contract:
[`survos/errand-contracts`](../../lib/errand-contracts). Design: `docs/design/errand-task-queue.md` in mono.

The queues live in survos-services' RabbitMQ vhost: exchange `survos.tasks.v1` (direct, one queue per
capability: `tasks.asr`, `tasks.tts.omnivoice`, …) and `survos.replies.v1` (one queue per app, `replies.<app>`).

## A client app

```yaml
# config/packages/survos_errand.yaml
survos_errand:
    app: mediary
    dsn: '%env(ERRAND_AMQP_DSN)%'                      # phpamqplib://user:pass@host:5672/vhost
    outbox: 'doctrine://default?queue_name=errand_outbox'
    reply_inbox: true                                    # needs framework.messenger.identity_stamps
```

```php
$sender->send(TranscribeAudio::create(new InputRef($url, 'sha1:…'), new TranscribeParams(), 'mediary', 'mediary', ref: $asset->id));
$em->flush();   // with an outbox, the errand leaves only if this commits

#[AsMessageHandler]
final class TranscriptArrived { public function __invoke(Reply $reply): void { /* store $reply->output links */ } }
```

Consume `errand_tasks.outbox` (forwards errands) and `errand_replies_in` (replies) with the app's workers.

## An edge worker

```yaml
survos_errand:
    app: omen
    send: false
    receive_replies: false
    serve: [tasks.asr]
```

```bash
bin/console messenger:consume tasks.asr --keepalive=15 --stop-when-empty --time-limit=3600
```

A served queue is consumed one errand at a time, never retried by the broker (the handler retries
in-process and sends a `failed` reply), dead-letters what it cannot decode to `survos.tasks.v1.dlx`, and has a
6 h `x-consumer-timeout`. `--keepalive` keeps AMQP heartbeats going while a handler works for minutes.
Reply with `ErrandSender::reply($reply, $errand->replyTo(), $envelope)` (declare `Envelope $envelope` after the
message in the handler): its message_id derives from the task's, so a duplicate is dropped by the client.

`auto_setup` is off: production exchanges and queues are declared by provisioning, because RabbitMQ refuses
to redeclare a queue with different arguments.
