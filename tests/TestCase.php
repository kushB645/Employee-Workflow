<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private const TEST_DATABASE = 'eev_workforce_test';

    private const TEST_DB_HOST = '127.0.0.1';

    private const TEST_DB_PORT = '13317';

    private const TEST_DB_USERNAME = 'eev_test_runner';

    protected function setUp(): void
    {
        self::assertSafeTestDatabaseConfiguration();

        parent::setUp();
    }

    private static function assertSafeTestDatabaseConfiguration(): void
    {
        if (
            getenv('APP_ENV') !== 'testing'
            || getenv('DB_CONNECTION') !== 'sqlite'
            || getenv('DB_DATABASE') !== ':memory:'
            || (getenv('DB_URL') !== false && getenv('DB_URL') !== '')
        ) {
            throw new RuntimeException('Tests require the isolated in-memory SQLite default connection.');
        }

        $settingNames = [
            'ORG_TEST_DB_HOST',
            'ORG_TEST_DB_PORT',
            'ORG_TEST_DB_DATABASE',
            'ORG_TEST_DB_USERNAME',
            'ORG_TEST_DB_PASSWORD',
            'ORG_TEST_DB_SSL_CA',
        ];
        $settings = [];

        foreach ($settingNames as $settingName) {
            $value = getenv($settingName);
            $settings[$settingName] = $value === false || trim($value) === '' ? null : $value;
        }

        $providedSettings = array_filter($settings, static fn (?string $value): bool => $value !== null);

        if ($providedSettings === []) {
            return;
        }

        if (count($providedSettings) !== count($settingNames)) {
            throw new RuntimeException('MySQL integration settings must be provided as a complete set.');
        }

        if (
            $settings['ORG_TEST_DB_HOST'] !== self::TEST_DB_HOST
            || $settings['ORG_TEST_DB_PORT'] !== self::TEST_DB_PORT
            || $settings['ORG_TEST_DB_DATABASE'] !== self::TEST_DATABASE
            || $settings['ORG_TEST_DB_USERNAME'] !== self::TEST_DB_USERNAME
        ) {
            throw new RuntimeException('MySQL integration tests may only use the dedicated loopback test database and account.');
        }

        $providedCaPath = realpath($settings['ORG_TEST_DB_SSL_CA']);
        $expectedCaPath = realpath(sys_get_temp_dir().DIRECTORY_SEPARATOR.'EEV-Workforce-MySQL-Integration-Test'.DIRECTORY_SEPARATOR.'ca.pem');

        if ($providedCaPath === false || $expectedCaPath === false || $providedCaPath !== $expectedCaPath) {
            throw new RuntimeException('MySQL integration tests require the dedicated local test CA certificate.');
        }
    }
}
