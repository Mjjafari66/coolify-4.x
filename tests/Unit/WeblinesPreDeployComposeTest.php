<?php

// Weblines: the pre-deployment command runs in the new image, not in the old container (zachin.market, 2026-12-29).

use Symfony\Component\Yaml\Yaml;

function predeployFixture(array $service = []): string
{
    return Yaml::dump([
        'services' => ['abc-123' => array_merge([
            'image' => 'abc:new',
            'container_name' => 'abc-123',
            'restart' => 'unless-stopped',
            'expose' => ['8000'],
            'ports' => ['80:8000'],
            'networks' => ['coolify' => ['aliases' => ['abc-123', 'db'], 'ipv4_address' => '10.0.0.9']],
            'mem_limit' => '512M',
            'pids_limit' => 512,
            'env_file' => ['.env'],
            'healthcheck' => ['test' => ['CMD-SHELL', 'true']],
            'labels' => ['traefik.enable=true', 'coolify.applicationId=7'],
            'volumes' => ['data:/data'],
        ], $service)],
        'networks' => ['coolify' => ['external' => true, 'name' => 'coolify']],
        'volumes' => ['data' => ['name' => 'data', 'external' => false]],
    ], 10);
}

it('keeps the image, variables, volumes and limits of the new version', function () {
    $compose = Yaml::parse(weblinesPreDeployCompose(predeployFixture(), 'python manage.py migrate'));
    $service = $compose['services'][WEBLINES_PREDEPLOY_SERVICE];

    expect($compose['services'])->toHaveCount(1)
        ->and($service['image'])->toBe('abc:new')
        ->and($service['env_file'])->toBe(['.env'])
        ->and($service['volumes'])->toBe(['data:/data'])
        ->and($service['mem_limit'])->toBe('512M')
        ->and($service['pids_limit'])->toBe(512)
        ->and($service['entrypoint'])->toBe(['sh', '-c', 'python manage.py migrate'])
        ->and($compose['volumes'])->toHaveKey('data');
});

it('never gets traffic, a name, a port or an address of the serving container', function () {
    $service = Yaml::parse(weblinesPreDeployCompose(predeployFixture(['command' => 'serve']), 'x'))['services'][WEBLINES_PREDEPLOY_SERVICE];

    expect($service)->not->toHaveKeys(['container_name'])
        ->not->toHaveKeys(['ports'])
        ->not->toHaveKeys(['expose'])
        ->not->toHaveKeys(['restart'])
        ->not->toHaveKeys(['healthcheck'])
        ->not->toHaveKeys(['command'])
        ->and($service['networks'])->toBe(['coolify'])
        ->and($service['labels'])->toBe(['coolify.managed=true']);
});

it('leaves shell variables for the container and puts the command on one line', function () {
    $service = Yaml::parse(weblinesPreDeployCompose(predeployFixture(), "echo \"\$DATABASE_URL\" 'a'\r\n&& true"))['services'][WEBLINES_PREDEPLOY_SERVICE];

    expect($service['entrypoint'][2])->toBe("echo \"\$\$DATABASE_URL\" 'a' && true");
});
