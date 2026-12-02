<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$expectedCa = realpath((getenv('LOCALAPPDATA') ?: '').DIRECTORY_SEPARATOR.'EEV-Workforce-MySQL-8.4.13.1'.DIRECTORY_SEPARATOR.'tls'.DIRECTORY_SEPARATOR.'ca.pem');

if (
    is_file(dirname(__DIR__).'/bootstrap/cache/config.php')
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || getenv('DB_DATABASE') !== ':memory:'
    || (getenv('DB_URL') !== false && getenv('DB_URL') !== '')
    || getenv('ORG_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('ORG_TEST_DB_PORT') !== '13318'
    || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test'
    || $expectedCa === false
    || realpath(getenv('ORG_TEST_DB_SSL_CA') ?: '') !== $expectedCa
    || ! getenv('EEV_TEST_ADMIN_PASSWORD')
) {
    throw new RuntimeException('Provisioning is restricted to the dedicated isolated local test instance.');
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.connections.isolated_bootstrap' => [
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'port' => '13318',
    'database' => 'eev_workforce_test',
    'username' => 'eev_test_admin',
    'password' => getenv('EEV_TEST_ADMIN_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
    'timezone' => '+00:00',
    'options' => [PDO::MYSQL_ATTR_SSL_CA => $expectedCa, PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
]]);

$connection = DB::connection('isolated_bootstrap');
$identity = $connection->selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');

if (
    $identity->version !== '8.4.13'
    || $identity->schema_name !== 'eev_workforce_test'
    || $identity->account_name !== 'eev_test_admin@127.0.0.1'
) {
    throw new RuntimeException('The isolated MySQL server identity did not match the test contract.');
}

$cipher = $connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
if (empty($cipher->Value)) {
    throw new RuntimeException('The isolated bootstrap connection must use verified TLS.');
}

$exitCode = Artisan::call('migrate', ['--database' => 'isolated_bootstrap', '--force' => true]);
if ($exitCode !== 0) {
    throw new RuntimeException('Isolated migrations did not complete.');
}

echo 'MySQL '.$identity->version.': isolated schema migrated over verified TLS.'.PHP_EOL;
