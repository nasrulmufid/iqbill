<?php

declare(strict_types=1);

use App\Models\MikrotikRouter;
use Illuminate\Support\Facades\Process;

test('docker-compose.yml renders two completely isolated IQ Bill instances without container, port, volume, network, DB, or cookie collisions', function () {
    $composePath = base_path('docker-compose.yml');
    $rawCompose = file_get_contents($composePath);

    expect($rawCompose)->toBeString()
        ->not->toMatch('/container_name:\s*iqbill_(web|app|queue|scheduler|db|redis|gowa)\b/')
        ->toContain('SESSION_COOKIE:')
        ->toContain('CACHE_PREFIX:')
        ->toContain('REDIS_PREFIX:')
        ->toContain('APP_HOST_BIND');

    $dockerCheck = Process::run(['docker', 'compose', 'version']);
    if (! $dockerCheck->successful()) {
        $this->markTestSkipped('Docker Compose CLI is not installed in this environment.');
    }

    $env1Path = tempnam(sys_get_temp_dir(), 'iqbill_env1_');
    $env2Path = tempnam(sys_get_temp_dir(), 'iqbill_env2_');

    try {
        file_put_contents($env1Path, implode("\n", [
            'COMPOSE_PROJECT_NAME=iqbill_cabang1',
            'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL=https://cabang1.isp.test',
            'APP_HOST_BIND=127.0.0.1',
            'APP_PORT=8081',
            'DB_DATABASE=iqbill_cabang1',
            'DB_USERNAME=iqbill_c1',
            'DB_PASSWORD=SecretDbPassOne123456',
            'DB_ROOT_PASSWORD=SecretRootPassOne123456',
            'REDIS_PASSWORD=SecretRedisPassOne123456',
            'ADMIN_PASSWORD=AdminPasswordOne123456',
            'GOWA_BASIC_AUTH_PASSWORD=SecretGowaPassOne123456',
            'GOWA_HOST_BIND=127.0.0.1',
            'GOWA_HOST_PORT=3001',
            'MYSQL_INNODB_BUFFER_POOL_SIZE=64M',
        ])."\n");

        file_put_contents($env2Path, implode("\n", [
            'COMPOSE_PROJECT_NAME=iqbill_cabang2',
            'APP_KEY=base64:BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=',
            'APP_URL=https://cabang2.isp.test',
            'APP_HOST_BIND=127.0.0.1',
            'APP_PORT=8082',
            'DB_DATABASE=iqbill_cabang2',
            'DB_USERNAME=iqbill_c2',
            'DB_PASSWORD=SecretDbPassTwo123456',
            'DB_ROOT_PASSWORD=SecretRootPassTwo123456',
            'REDIS_PASSWORD=SecretRedisPassTwo123456',
            'ADMIN_PASSWORD=AdminPasswordTwo123456',
            'GOWA_BASIC_AUTH_PASSWORD=SecretGowaPassTwo123456',
            'GOWA_HOST_BIND=127.0.0.1',
            'GOWA_HOST_PORT=3002',
            'MYSQL_INNODB_BUFFER_POOL_SIZE=64M',
        ])."\n");

        $cleanPath = (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin');
        $cleanHome = (string) (getenv('HOME') ?: '/tmp');

        $res1 = Process::path(base_path())->run([
            'env', '-i', "PATH={$cleanPath}", "HOME={$cleanHome}",
            'docker', 'compose', '--env-file', $env1Path, '-f', $composePath, 'config', '--format', 'json',
        ]);
        $res2 = Process::path(base_path())->run([
            'env', '-i', "PATH={$cleanPath}", "HOME={$cleanHome}",
            'docker', 'compose', '--env-file', $env2Path, '-f', $composePath, 'config', '--format', 'json',
        ]);

        expect($res1->successful())->toBeTrue($res1->errorOutput())
            ->and($res2->successful())->toBeTrue($res2->errorOutput());

        $cfg1 = json_decode($res1->output(), true, 512, JSON_THROW_ON_ERROR);
        $cfg2 = json_decode($res2->output(), true, 512, JSON_THROW_ON_ERROR);

        expect($cfg1['name'])->toBe('iqbill_cabang1')
            ->and($cfg2['name'])->toBe('iqbill_cabang2');

        $containers1 = array_values(array_map(fn ($s) => $s['container_name'], $cfg1['services']));
        $containers2 = array_values(array_map(fn ($s) => $s['container_name'], $cfg2['services']));

        expect($containers1)->toHaveCount(7)
            ->and($containers2)->toHaveCount(7)
            ->and(array_intersect($containers1, $containers2))->toBeEmpty()
            ->and($cfg1['services']['web']['container_name'])->toBe('iqbill_cabang1_web')
            ->and($cfg2['services']['web']['container_name'])->toBe('iqbill_cabang2_web')
            ->and($cfg1['services']['db']['container_name'])->toBe('iqbill_cabang1_db')
            ->and($cfg2['services']['db']['container_name'])->toBe('iqbill_cabang2_db');

        // Verify distinct published host ports & loopback binds
        expect((string) $cfg1['services']['web']['ports'][0]['published'])->toBe('8081')
            ->and((string) $cfg2['services']['web']['ports'][0]['published'])->toBe('8082')
            ->and((string) $cfg1['services']['web']['ports'][0]['host_ip'])->toBe('127.0.0.1')
            ->and((string) $cfg1['services']['gowa']['ports'][0]['published'])->toBe('3001')
            ->and((string) $cfg2['services']['gowa']['ports'][0]['published'])->toBe('3002');

        // Verify isolated DB, session cookie, cache prefix, redis prefix, and GOWA device ID
        $appEnv1 = $cfg1['services']['app']['environment'];
        $appEnv2 = $cfg2['services']['app']['environment'];

        expect($appEnv1['DB_DATABASE'])->toBe('iqbill_cabang1')
            ->and($appEnv2['DB_DATABASE'])->toBe('iqbill_cabang2')
            ->and($appEnv1['SESSION_COOKIE'])->toBe('iqbill_cabang1_session')
            ->and($appEnv2['SESSION_COOKIE'])->toBe('iqbill_cabang2_session')
            ->and($appEnv1['CACHE_PREFIX'])->toBe('iqbill_cabang1_')
            ->and($appEnv2['CACHE_PREFIX'])->toBe('iqbill_cabang2_')
            ->and($appEnv1['REDIS_PREFIX'])->toBe('iqbill_cabang1_database_')
            ->and($appEnv2['REDIS_PREFIX'])->toBe('iqbill_cabang2_database_')
            ->and($appEnv1['GOWA_DEVICE_ID'])->toBe('iqbill_cabang1')
            ->and($appEnv2['GOWA_DEVICE_ID'])->toBe('iqbill_cabang2');

        // Verify distinct named volumes and isolated bridge networks
        $vols1 = array_values(array_map(fn ($v) => $v['name'], $cfg1['volumes']));
        $vols2 = array_values(array_map(fn ($v) => $v['name'], $cfg2['volumes']));
        $nets1 = array_values(array_map(fn ($n) => $n['name'], $cfg1['networks']));
        $nets2 = array_values(array_map(fn ($n) => $n['name'], $cfg2['networks']));

        expect(array_intersect($vols1, $vols2))->toBeEmpty()
            ->and(array_intersect($nets1, $nets2))->toBeEmpty();
    } finally {
        @unlink($env1Path);
        @unlink($env2Path);
    }
});

test('iqbill.sh passes bash syntax check and exposes multi-instance CLI options', function () {
    $scriptPath = base_path('iqbill.sh');

    $syntax = Process::run(['bash', '-n', $scriptPath]);
    expect($syntax->successful())->toBeTrue($syntax->errorOutput());

    $help = Process::run(['bash', $scriptPath, '--help']);
    expect($help->successful())->toBeTrue()
        ->and($help->output())->toContain('--instance NAME')
        ->and($help->output())->toContain('list')
        ->and($help->output())->toContain('iqbill_cabang1')
        ->and($help->output())->toContain('iqbill_cabang2');
});

test('MikrotikRouter SSRF host validator blocks custom multi-instance internal Docker container names', function () {
    expect(MikrotikRouter::isValidHost('iqbill-cabang2-gowa'))->toBeFalse()
        ->and(MikrotikRouter::isValidHost('iqbill-cabang2-db'))->toBeFalse()
        ->and(MikrotikRouter::isValidHost('iqbill-cabang2-redis'))->toBeFalse()
        ->and(MikrotikRouter::isValidHost('tenant2-app'))->toBeFalse()
        ->and(MikrotikRouter::isValidHost('tenant2_web'))->toBeFalse()
        ->and(MikrotikRouter::isValidHost('nas-web.isp.net'))->toBeTrue()
        ->and(MikrotikRouter::isValidHost('10.20.30.1'))->toBeTrue();
});

test('docker-compose.yml remains 100% backward compatible for single-instance .env without COMPOSE_PROJECT_NAME', function () {
    $dockerCheck = Process::run(['docker', 'compose', 'version']);
    if (! $dockerCheck->successful()) {
        $this->markTestSkipped('Docker Compose CLI is not installed in this environment.');
    }

    $envPath = tempnam(sys_get_temp_dir(), 'iqbill_single_');
    try {
        file_put_contents($envPath, implode("\n", [
            'APP_KEY=base64:CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC=',
            'DB_PASSWORD=SingleDbPassword123456',
            'DB_ROOT_PASSWORD=SingleRootPassword123456',
            'REDIS_PASSWORD=SingleRedisPassword123456',
            'ADMIN_PASSWORD=SingleAdminPassword123456',
            'GOWA_BASIC_AUTH_PASSWORD=SingleGowaPassword123456',
        ])."\n");

        $cleanPath = (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin');
        $cleanHome = (string) (getenv('HOME') ?: '/tmp');

        $res = Process::path(base_path())->run([
            'env', '-i', "PATH={$cleanPath}", "HOME={$cleanHome}",
            'docker', 'compose', '--env-file', $envPath, '-f', base_path('docker-compose.yml'), 'config', '--format', 'json',
        ]);

        expect($res->successful())->toBeTrue($res->errorOutput());

        $cfg = json_decode($res->output(), true, 512, JSON_THROW_ON_ERROR);
        expect($cfg['services']['web']['container_name'])->toBe('iqbill_web')
            ->and($cfg['services']['app']['container_name'])->toBe('iqbill_app')
            ->and($cfg['services']['db']['container_name'])->toBe('iqbill_db')
            ->and($cfg['services']['redis']['container_name'])->toBe('iqbill_redis')
            ->and($cfg['services']['gowa']['container_name'])->toBe('iqbill_gowa')
            ->and((string) $cfg['services']['web']['ports'][0]['published'])->toBe('8080')
            ->and((string) $cfg['services']['gowa']['ports'][0]['published'])->toBe('3000')
            ->and($cfg['services']['app']['environment']['SESSION_COOKIE'])->toBe('iqbill_session');
    } finally {
        @unlink($envPath);
    }
});
