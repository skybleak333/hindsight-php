<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Symfony\Fixtures;

use Fedoseev\Hindsight\Symfony\HindsightBundle;
use Fedoseev\Hindsight\Symfony\Messenger\RetainMemory;
use Fedoseev\Hindsight\Symfony\Webhook\HindsightRequestParser;
use Fedoseev\Hindsight\Testing\FakeServer;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A Symfony application configured as the README says, with Hindsight replaced by the in-memory server.
 */
final class AppKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle, new HindsightBundle];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/hindsight-php-kernel-'.getmypid().'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/hindsight-php-kernel-'.getmypid().'/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            'messenger' => [
                'failure_transport' => 'failed',
                'transports' => [
                    'memory' => ['dsn' => 'in-memory://?serialize=true', 'retry_strategy' => ['max_retries' => 2, 'delay' => 0]],
                    'failed' => 'in-memory://',
                ],
                'routing' => [
                    RetainMemory::class => 'memory',
                    ConsumeRemoteEventMessage::class => 'memory',
                ],
            ],
            'webhook' => ['routing' => ['hindsight' => ['service' => HindsightRequestParser::class, 'secret' => 'test-secret']]],
        ]);
        $container->extension('hindsight', ['http_client' => FakeServer::class]);

        $container->services()
            ->defaults()->autowire()->autoconfigure()->public()
            ->set('logger', NullLogger::class)
            ->set(FakeServer::class)
            ->set(RecordingConsumer::class);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@FrameworkBundle/Resources/config/routing/webhook.php')->prefix('/webhook');
    }
}
