<?php

declare(strict_types=1);

namespace Survos\ErrandBundle;

use Survos\ErrandBundle\Messenger\ErrandSerializer;
use Survos\ErrandContracts\Capability;
use Survos\ErrandContracts\Errands;
use Survos\ErrandContracts\Reply;
use Survos\ErrandContracts\Wire\WireCodec;
use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Errands on the shared queues (exchange survos.tasks.v1, one queue per capability; replies on
 * survos.replies.v1, one queue per app). An app declares its role and gets the Messenger transports and
 * routing prepended:
 *
 *     survos_errand:
 *         app: jardinado                 # replies arrive on replies.jardinado
 *         dsn: '%env(ERRAND_AMQP_DSN)%'  # phpamqplib://user:pass@host:5672/vhost (no exchange)
 *         send: true                     # transport errand_tasks; errands are routed to it
 *         outbox: 'doctrine://default?queue_name=errand_outbox'   # optional, see below
 *         receive_replies: true          # transport errand_replies_in (queue replies.<app>)
 *         serve: [tasks.asr]             # an edge worker: one transport per capability queue
 *
 * outbox stores each errand in the app's DB transaction and forwards it when that outbox is consumed
 * (Symfony 8.2's transport `outbox` option); consume `errand_tasks.outbox` with the app's other workers.
 *
 * A capability queue is consumed one errand at a time (prefetch 1), never retried through the broker
 * (a worker retries in-process, then sends a failed reply), and dead-letters what it cannot decode. It is a
 * quorum queue. Its consumer timeout (one errand, a 3 h interview, can take half an hour) and its delivery
 * limit (a task that kills its worker every time is dead-lettered, not redelivered forever) are a broker
 * policy, `errand-tasks`, which provisioning sets: RabbitMQ 4 refuses x-consumer-timeout on classic queues,
 * and queue arguments cannot be changed later while a policy can. Run its consumer with --keepalive so AMQP
 * heartbeats continue while a handler works.
 */
#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosErrandBundle extends AbstractSurvosBundle
{
    public const string SERIALIZER = 'survos_errand.serializer';
    public const string TASKS_TRANSPORT = 'errand_tasks';
    public const string REPLIES_TRANSPORT = 'errand_replies';
    public const string REPLIES_IN_TRANSPORT = 'errand_replies_in';
    public const string DEAD_LETTER_EXCHANGE = 'survos.tasks.v1.dlx';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('app')->isRequired()->cannotBeEmpty()->info('This app\'s short name; its replies arrive on replies.<app>.')->end()
                ->scalarNode('dsn')->defaultValue('%env(ERRAND_AMQP_DSN)%')->info('phpamqplib://user:pass@host:port/vhost, without an exchange.')->end()
                ->booleanNode('send')->defaultTrue()->info('Send errands (transport errand_tasks).')->end()
                ->scalarNode('outbox')->defaultNull()->info('Outbox for errand_tasks, e.g. doctrine://default?queue_name=errand_outbox.')->end()
                ->booleanNode('receive_replies')->defaultTrue()->info('Consume replies.<app> (transport errand_replies_in).')->end()
                ->booleanNode('reply_inbox')->defaultFalse()->info('Enable Messenger\'s inbox on errand_replies_in (needs identity_stamps and doctrine_transaction).')->end()
                ->arrayNode('serve')->scalarPrototype()->end()->info('Capability queues this app serves as an edge worker, e.g. [tasks.asr].')->end()
                ->booleanNode('auto_setup')->defaultFalse()->info('Declare exchanges and queues on first use. Off in production: provisioning declares them.')->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services();
        $services->set(WireCodec::class);
        $services->set(self::SERIALIZER, ErrandSerializer::class)->args([service(WireCodec::class)]);
        $services->alias(ErrandSerializer::class, self::SERIALIZER);
        $services->set(ErrandSender::class)->args([service('messenger.default_bus')])->public();
        $builder->setParameter('survos_errand.app', $config['app']);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::prependExtension($container, $builder);

        // Prepending runs before this bundle's config is processed, so process it here.
        $extension = $this->getContainerExtension() ?? throw new \LogicException('No container extension.');
        $configuration = $extension->getConfiguration([], $builder) ?? throw new \LogicException('No configuration.');
        $config = new Processor()->processConfiguration($configuration, $builder->getExtensionConfig('survos_errand'));

        // Symfony 8.2 configures Messenger at its own root key; framework.messenger is forwarded to it.
        $messenger = self::messengerConfig($config);
        $builder->hasExtension('messenger')
            ? $builder->prependExtensionConfig('messenger', $messenger)
            : $builder->prependExtensionConfig('framework', ['messenger' => $messenger]);
    }

    /**
     * The Messenger transports and routing for a role. Public and static so the shape is testable.
     *
     * @param array<string, mixed> $config processed survos_errand config
     *
     * @return array<string, mixed>
     */
    public static function messengerConfig(array $config): array
    {
        $dsn = rtrim((string) $config['dsn'], '/');
        $common = [
            'auto_setup' => (bool) $config['auto_setup'],
            'confirm_enabled' => true,
            'confirm_timeout' => 10,
            'heartbeat' => 60,
            // No broker retries on errand queues: no delay exchange or queues at all.
            'delay' => ['enabled' => false],
        ];
        $transports = $routing = [];

        if ($config['send']) {
            $transports[self::TASKS_TRANSPORT] = [
                'dsn' => $dsn.'/'.Capability::TASKS_EXCHANGE,
                'serializer' => self::SERIALIZER,
                'retry_strategy' => ['max_retries' => 0],
                'options' => $common + ['exchange' => ['name' => Capability::TASKS_EXCHANGE, 'type' => 'direct']],
            ] + ($config['outbox'] ? ['outbox' => $config['outbox']] : []);
            foreach (Errands::SHAPES as $class) {
                if (Reply::class !== $class) {
                    $routing[$class] = self::TASKS_TRANSPORT;
                }
            }
        }

        foreach ($config['serve'] as $queue) {
            $transports[$queue] = [
                'dsn' => $dsn.'/'.Capability::TASKS_EXCHANGE,
                'serializer' => self::SERIALIZER,
                'retry_strategy' => ['max_retries' => 0],
                'options' => $common + [
                    'exchange' => ['name' => Capability::TASKS_EXCHANGE, 'type' => 'direct'],
                    'prefetch_count' => 1,
                    'queues' => [$queue => [
                        'binding_keys' => [$queue],
                        'arguments' => [
                            'x-queue-type' => 'quorum',
                            'x-dead-letter-exchange' => self::DEAD_LETTER_EXCHANGE,
                            'x-dead-letter-routing-key' => $queue,
                        ],
                    ]],
                ],
            ];
        }

        if ([] !== $config['serve']) {
            $transports[self::REPLIES_TRANSPORT] = [
                'dsn' => $dsn.'/'.Capability::REPLIES_EXCHANGE,
                'serializer' => self::SERIALIZER,
                'retry_strategy' => ['max_retries' => 0],
                'options' => $common + ['exchange' => ['name' => Capability::REPLIES_EXCHANGE, 'type' => 'direct']],
            ];
            $routing[Reply::class] = self::REPLIES_TRANSPORT;
        }

        if ($config['receive_replies']) {
            $queue = Capability::repliesQueue((string) $config['app']);
            $transports[self::REPLIES_IN_TRANSPORT] = [
                'dsn' => $dsn.'/'.Capability::REPLIES_EXCHANGE,
                'serializer' => self::SERIALIZER,
                // A reply that cannot be applied goes to the app's own (Doctrine) failure transport.
                'retry_strategy' => ['max_retries' => 0],
                'options' => $common + [
                    'exchange' => ['name' => Capability::REPLIES_EXCHANGE, 'type' => 'direct'],
                    'prefetch_count' => 10,
                    'queues' => [$queue => ['binding_keys' => [(string) $config['app']]]],
                ],
            ] + ($config['reply_inbox'] ? ['inbox' => ['enabled' => true]] : []);
        }

        return ['transports' => $transports, 'routing' => $routing];
    }
}
