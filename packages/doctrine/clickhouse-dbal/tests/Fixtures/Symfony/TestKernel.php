<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Fixtures\Symfony;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    private string $tempDir;

    public function __construct(string $environment = 'test', bool $debug = true, ?string $tempDir = null)
    {
        parent::__construct($environment, $debug);
        $this->tempDir = $tempDir ?? sys_get_temp_dir().'/clickhouse_dbal_symfony_'.bin2hex(random_bytes(6));
    }

    /** @return iterable<BundleInterface> */
    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle,
            new DoctrineBundle,
        ];
    }

    public function getProjectDir(): string
    {
        return $this->tempDir;
    }

    public function getCacheDir(): string
    {
        return $this->tempDir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->tempDir.'/log';
    }

    public function getTempDir(): string
    {
        return $this->tempDir;
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('clickhouse_fixture_dir', __DIR__);
        });
        $loader->load(__DIR__.'/config/packages/framework.yaml');
        $loader->load(__DIR__.'/config/packages/doctrine.yaml');
        $loader->load(__DIR__.'/config/services.yaml');
    }
}
