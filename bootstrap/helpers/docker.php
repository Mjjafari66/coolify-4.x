<?php

use App\Enums\ProxySslMode;
use App\Enums\ProxyTypes;
use App\Models\Application;
use App\Models\ApplicationPreview;
use App\Models\Server;
use App\Models\ServiceApplication;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Url\Url;
use Symfony\Component\Yaml\Yaml;
use Visus\Cuid2\Cuid2;

function getCurrentApplicationContainerStatus(Server $server, int $id, ?int $pullRequestId = null, ?bool $includePullrequests = false): Collection
{
    $containers = collect([]);
    if (! $server->isSwarm()) {
        $containers = instant_remote_process(["docker ps -a --filter='label=coolify.applicationId={$id}' --format '{{json .}}' "], $server);
        $containers = format_docker_command_output_to_json($containers);

        $containers = $containers->map(function ($container) use ($pullRequestId, $includePullrequests) {
            $labels = data_get($container, 'Labels');
            $containerName = data_get($container, 'Names');
            $hasPrLabel = str($labels)->contains('coolify.pullRequestId=');
            $prLabelValue = null;

            if ($hasPrLabel) {
                preg_match('/coolify\.pullRequestId=(\d+)/', $labels, $matches);
                $prLabelValue = $matches[1] ?? null;
            }

            // Treat pullRequestId=0 or missing label as base deployment (convention: 0 = no PR)
            $isBaseDeploy = ! $hasPrLabel || (int) $prLabelValue === 0;

            // If we're looking for a specific PR and this is a base deployment, exclude it
            if ($pullRequestId !== null && $pullRequestId !== 0 && $isBaseDeploy) {
                return null;
            }

            // If this is a base deployment, include it when not filtering for PRs
            if ($isBaseDeploy) {
                return $container;
            }

            if ($includePullrequests) {
                return $container;
            }
            if ($pullRequestId !== null && $pullRequestId !== 0 && str($labels)->contains("coolify.pullRequestId={$pullRequestId}")) {
                return $container;
            }

            return null;
        });

        $filtered = $containers->filter();

        return $filtered;
    }

    return $containers;
}

function getCurrentServiceContainerStatus(Server $server, int $id): Collection
{
    $containers = collect([]);
    if (! $server->isSwarm()) {
        $containers = instant_remote_process(["docker ps -a --filter='label=coolify.serviceId={$id}' --format '{{json .}}' "], $server);
        $containers = format_docker_command_output_to_json($containers);

        return $containers->filter();
    }

    return $containers;
}

function format_docker_command_output_to_json($rawOutput): Collection
{
    $outputLines = explode(PHP_EOL, $rawOutput);
    if (count($outputLines) === 1) {
        $outputLines = collect($outputLines[0]);
    } else {
        $outputLines = collect($outputLines);
    }

    try {
        return $outputLines
            ->reject(fn ($line) => empty($line))
            ->map(fn ($outputLine) => json_decode($outputLine, true, flags: JSON_THROW_ON_ERROR));
    } catch (Throwable) {
        return collect([]);
    }
}

function format_docker_labels_to_json(string|array $rawOutput): Collection
{
    if (is_array($rawOutput)) {
        return collect($rawOutput);
    }
    $outputLines = explode(PHP_EOL, $rawOutput);

    return collect($outputLines)
        ->reject(fn ($line) => empty($line))
        ->map(function ($outputLine) {
            $outputArray = explode(',', $outputLine);

            return collect($outputArray)
                ->map(function ($outputLine) {
                    return explode('=', $outputLine);
                })
                ->mapWithKeys(function ($outputLine) {
                    return [$outputLine[0] => $outputLine[1]];
                });
        })[0];
}

function format_docker_envs_to_json($rawOutput)
{
    try {
        $outputLines = json_decode($rawOutput, true, flags: JSON_THROW_ON_ERROR);

        return collect(data_get($outputLines[0], 'Config.Env', []))->mapWithKeys(function ($env) {
            $env = explode('=', $env, 2);

            return [$env[0] => $env[1]];
        });
    } catch (Throwable) {
        return collect([]);
    }
}
function checkMinimumDockerEngineVersion($dockerVersion)
{
    $majorDockerVersion = (int) str($dockerVersion)->before('.')->value();
    $requiredDockerVersion = (int) str(config('constants.docker.minimum_required_version'))->before('.')->value();
    if ($majorDockerVersion < $requiredDockerVersion) {
        $dockerVersion = null;
    }

    return $dockerVersion;
}
function escapeShellValue(string $value): string
{
    return "'".str_replace("'", "'\\''", $value)."'";
}

function executeInDocker(string $containerId, string $command)
{
    $escapedCommand = str_replace("'", "'\\''", $command);

    return "docker exec {$containerId} bash -c '{$escapedCommand}'";
}

function getContainerStatus(Server $server, string $container_id, bool $all_data = false, bool $throwError = false)
{
    if ($server->isSwarm()) {
        $container = instant_remote_process(["docker service ls --filter 'name={$container_id}' --format '{{json .}}' "], $server, $throwError);
    } else {
        $container = instant_remote_process(["docker inspect --format '{{json .}}' {$container_id}"], $server, $throwError);
    }
    if (! $container) {
        return 'exited';
    }
    $container = format_docker_command_output_to_json($container);
    if ($container->isEmpty()) {
        return 'exited';
    }
    if ($all_data) {
        return $container[0];
    }
    if ($server->isSwarm()) {
        $replicas = data_get($container[0], 'Replicas');
        $replicas = explode('/', $replicas);
        $active = (int) $replicas[0];
        $total = (int) $replicas[1];
        if ($active === $total) {
            return 'running';
        } else {
            return 'starting';
        }
    } else {
        return data_get($container[0], 'State.Status', 'exited');
    }
}

function generateApplicationContainerName(Application $application, $pull_request_id = 0)
{
    // TODO: refactor generateApplicationContainerName, we do not need $application and $pull_request_id

    $consistent_container_name = $application->settings->is_consistent_container_name_enabled;
    $now = now()->format('Hisu');
    if ($pull_request_id !== 0 && $pull_request_id !== null) {
        return $application->uuid.'-pr-'.$pull_request_id;
    } else {
        if ($consistent_container_name) {
            return $application->uuid;
        }

        return $application->uuid.'-'.$now;
    }
}
function get_port_from_dockerfile($dockerfile): ?int
{
    $dockerfile_array = explode("\n", $dockerfile);
    $found_exposed_port = null;
    foreach ($dockerfile_array as $line) {
        $line_str = str($line)->trim();
        if ($line_str->startsWith('EXPOSE')) {
            $found_exposed_port = $line_str->replace('EXPOSE', '')->trim();
            break;
        }
    }
    if ($found_exposed_port) {
        return (int) $found_exposed_port->value();
    }

    return null;
}

function defaultDatabaseLabels($database)
{
    $labels = collect([]);
    $labels->push('coolify.managed=true');
    $labels->push('coolify.type=database');
    $labels->push('coolify.databaseId='.$database->id);
    $labels->push('coolify.resourceName='.Str::slug($database->name));
    $labels->push('coolify.serviceName='.Str::slug($database->name));
    $labels->push('coolify.projectName='.Str::slug($database->project()->name));
    $labels->push('coolify.environmentName='.Str::slug($database->environment->name));
    $labels->push('coolify.database.subType='.$database->type());

    return $labels;
}

function defaultLabels($id, $name, string $projectName, string $resourceName, string $environment, $pull_request_id = 0, string $type = 'application', $subType = null, $subId = null, $subName = null)
{
    $labels = collect([]);
    $labels->push('coolify.managed=true');
    $labels->push('coolify.version='.config('constants.coolify.version'));
    $labels->push('coolify.'.$type.'Id='.$id);
    $labels->push("coolify.type=$type");
    $labels->push('coolify.name='.Str::slug($name));
    $labels->push('coolify.resourceName='.Str::slug($resourceName));
    $labels->push('coolify.projectName='.Str::slug($projectName));
    $labels->push('coolify.serviceName='.Str::slug($subName ?? $resourceName));
    $labels->push('coolify.environmentName='.Str::slug($environment));

    $labels->push('coolify.pullRequestId='.$pull_request_id);
    if ($type === 'service') {
        $subId && $labels->push('coolify.service.subId='.$subId);
        $subType && $labels->push('coolify.service.subType='.$subType);
        $subName && $labels->push('coolify.service.subName='.Str::slug($subName));
    }

    return $labels;
}

function generateServiceSpecificFqdns(ServiceApplication|Application $resource)
{
    if ($resource->getMorphClass() === ServiceApplication::class) {
        $uuid = data_get($resource, 'uuid');
        $server = data_get($resource, 'service.server');
        $environment_variables = data_get($resource, 'service.environment_variables');
        $type = $resource->serviceType();
    } elseif ($resource->getMorphClass() === Application::class) {
        $uuid = data_get($resource, 'uuid');
        $server = data_get($resource, 'destination.server');
        $environment_variables = data_get($resource, 'environment_variables');
        $type = $resource->serviceType();
    }
    if (is_null($server) || is_null($type)) {
        return collect([]);
    }
    $variables = collect($environment_variables);
    $payload = collect([]);
    switch ($type) {
        case $type?->contains('minio'):
            $MINIO_BROWSER_REDIRECT_URL = $variables->where('key', 'MINIO_BROWSER_REDIRECT_URL')->first();
            $MINIO_SERVER_URL = $variables->where('key', 'MINIO_SERVER_URL')->first();

            if (is_null($MINIO_BROWSER_REDIRECT_URL) || is_null($MINIO_SERVER_URL)) {
                return collect([]);
            }

            if (str($MINIO_BROWSER_REDIRECT_URL->value ?? '')->isEmpty()) {
                $MINIO_BROWSER_REDIRECT_URL->update([
                    'value' => generateUrl(server: $server, random: 'console-'.$uuid, forceHttps: true),
                ]);
            }
            if (str($MINIO_SERVER_URL->value ?? '')->isEmpty()) {
                $MINIO_SERVER_URL->update([
                    'value' => generateUrl(server: $server, random: 'minio-'.$uuid, forceHttps: true),
                ]);
            }
            $payload = collect([
                $MINIO_BROWSER_REDIRECT_URL->value.':9001',
                $MINIO_SERVER_URL->value.':9000',
            ]);
            break;
        case $type?->contains('logto'):
            $LOGTO_ENDPOINT = $variables->where('key', 'LOGTO_ENDPOINT')->first();
            $LOGTO_ADMIN_ENDPOINT = $variables->where('key', 'LOGTO_ADMIN_ENDPOINT')->first();

            if (is_null($LOGTO_ENDPOINT) || is_null($LOGTO_ADMIN_ENDPOINT)) {
                return collect([]);
            }

            if (str($LOGTO_ENDPOINT->value ?? '')->isEmpty()) {
                $LOGTO_ENDPOINT->update([
                    'value' => generateUrl(server: $server, random: 'logto-'.$uuid),
                ]);
            }
            if (str($LOGTO_ADMIN_ENDPOINT->value ?? '')->isEmpty()) {
                $LOGTO_ADMIN_ENDPOINT->update([
                    'value' => generateUrl(server: $server, random: 'logto-admin-'.$uuid),
                ]);
            }
            $payload = collect([
                $LOGTO_ENDPOINT->value.':3001',
                $LOGTO_ADMIN_ENDPOINT->value.':3002',
            ]);
            break;
        case $type?->contains('garage'):
            $GARAGE_S3_API_URL = $variables->where('key', 'GARAGE_S3_API_URL')->first();
            $GARAGE_WEB_URL = $variables->where('key', 'GARAGE_WEB_URL')->first();
            $GARAGE_ADMIN_URL = $variables->where('key', 'GARAGE_ADMIN_URL')->first();

            if (is_null($GARAGE_S3_API_URL) || is_null($GARAGE_WEB_URL) || is_null($GARAGE_ADMIN_URL)) {
                return collect([]);
            }

            if (str($GARAGE_S3_API_URL->value ?? '')->isEmpty()) {
                $GARAGE_S3_API_URL->update([
                    'value' => generateUrl(server: $server, random: 's3-'.$uuid, forceHttps: true),
                ]);
            }
            if (str($GARAGE_WEB_URL->value ?? '')->isEmpty()) {
                $GARAGE_WEB_URL->update([
                    'value' => generateUrl(server: $server, random: 'web-'.$uuid, forceHttps: true),
                ]);
            }
            if (str($GARAGE_ADMIN_URL->value ?? '')->isEmpty()) {
                $GARAGE_ADMIN_URL->update([
                    'value' => generateUrl(server: $server, random: 'admin-'.$uuid, forceHttps: true),
                ]);
            }
            $payload = collect([
                $GARAGE_S3_API_URL->value.':3900',
                $GARAGE_WEB_URL->value.':3902',
                $GARAGE_ADMIN_URL->value.':3903',
            ]);
            break;
    }

    return $payload;
}

function fqdnLabelsForCaddy(string $network, string $uuid, Collection $domains, bool $is_force_https_enabled = false, $onlyPort = null, ?Collection $serviceLabels = null, ?bool $is_gzip_enabled = true, ?bool $is_stripprefix_enabled = true, ?string $service_name = null, ?string $image = null, string $redirect_direction = 'both', ?string $predefinedPort = null, bool $is_http_basic_auth_enabled = false, ?string $http_basic_auth_username = null, ?string $http_basic_auth_password = null)
{
    $labels = collect([]);
    if ($serviceLabels) {
        $labels->push("caddy_ingress_network={$uuid}");
    } else {
        $labels->push("caddy_ingress_network={$network}");
    }

    $is_http_basic_auth_enabled = $is_http_basic_auth_enabled && $http_basic_auth_username !== null && $http_basic_auth_password !== null;
    if ($is_http_basic_auth_enabled) {
        $hashedPassword = password_hash($http_basic_auth_password, PASSWORD_BCRYPT, ['cost' => 10]);
    }

    foreach ($domains as $loop => $domain) {
        $url = Url::fromString($domain);
        $host = $url->getHost();
        $path = $url->getPath();
        $host_without_www = str($host)->replace('www.', '');
        $schema = $url->getScheme();
        $port = $url->getPort();
        $handle = 'handle_path';
        if (! $is_stripprefix_enabled) {
            $handle = 'handle';
        }
        if (is_null($port) && ! is_null($onlyPort)) {
            $port = $onlyPort;
        }
        if (is_null($port) && $predefinedPort) {
            $port = $predefinedPort;
        }
        $labels->push("caddy_{$loop}={$schema}://{$host}");
        $labels->push("caddy_{$loop}.header=-Server");
        $labels->push("caddy_{$loop}.try_files={path} /index.html /index.php");

        if ($port) {
            $labels->push("caddy_{$loop}.{$handle}.{$loop}_reverse_proxy={{upstreams $port}}");
        } else {
            $labels->push("caddy_{$loop}.{$handle}.{$loop}_reverse_proxy={{upstreams}}");
        }
        $labels->push("caddy_{$loop}.{$handle}={$path}*");
        if ($is_gzip_enabled) {
            $labels->push("caddy_{$loop}.encode=zstd gzip");
        }
        if ($redirect_direction === 'www' && ! str($host)->startsWith('www.')) {
            $labels->push("caddy_{$loop}.redir={$schema}://www.{$host}{uri}");
        }
        if ($redirect_direction === 'non-www' && str($host)->startsWith('www.')) {
            $labels->push("caddy_{$loop}.redir={$schema}://{$host_without_www}{uri}");
        }
        if ($is_http_basic_auth_enabled) {
            $labels->push("caddy_{$loop}.basicauth.{$http_basic_auth_username}=\"{$hashedPassword}\"");
        }
    }

    return $labels->sort();
}

/**
 * Drop user-supplied proxy labels that can collide across applications.
 *
 * Traefik merges routers/services with identical names coming from different
 * containers into one load balancer, which makes requests round-robin between
 * unrelated applications. Only labels whose router/service name contains the
 * application uuid are kept. Labels with unresolved ${VAR} placeholders are
 * dropped as well because compose variables are never expanded in labels.
 */
function filterUnsafeComposeProxyLabels(Collection $labels, string $uuid): Collection
{
    return $labels->filter(function ($label) use ($uuid) {
        if (! is_string($label)) {
            return true;
        }
        if (preg_match('/\$\{[^}]+\}/', $label)) {
            return false;
        }
        if (preg_match('/^traefik\.http\.(routers|services)\.([^.]+)\./', $label, $matches)) {
            return str_contains($matches[2], $uuid);
        }

        return true;
    })->values();
}

function inferComposeServicePort(array $service): ?int
{
    foreach (data_get($service, 'expose', []) as $expose) {
        if (is_numeric($expose)) {
            return (int) $expose;
        }

        if (is_string($expose) && preg_match('/^(\d+)/', $expose, $matches)) {
            return (int) $matches[1];
        }
    }

    foreach (data_get($service, 'ports', []) as $port) {
        if (! is_string($port)) {
            continue;
        }

        $target = str_contains($port, ':') ? last(explode(':', $port)) : $port;

        if (preg_match('/^(\d+)/', $target, $matches)) {
            return (int) $matches[1];
        }
    }

    return null;
}

function extractHttpHealthcheckUrl(mixed $test): ?string
{
    if (is_string($test)) {
        $command = $test;
    } elseif (is_array($test)) {
        $parts = $test;
        if (isset($parts[0]) && in_array(strtoupper((string) $parts[0]), ['CMD', 'CMD-SHELL'], true)) {
            array_shift($parts);
        }
        $command = implode(' ', array_map('strval', $parts));
    } else {
        return null;
    }

    if (! preg_match('#https?://[^\s\'"]+#i', $command, $matches)) {
        return null;
    }

    return $matches[0];
}

function buildHttpHealthcheckShell(string $url, string $method = 'GET'): string
{
    $escapedUrl = escapeshellarg($url);
    $escapedMethod = escapeshellarg($method);
    $pythonUrl = str_replace("'", "\\'", $url);
    // Weblines: node:*-slim has none of the three tools, so a healthy app never passed. Node checks
    // only there; elsewhere a failed check must not pay for one more slow start.
    $nodeUrl = $pythonUrl;
    $nodeMethod = preg_match('/^[A-Z]+$/', $method) ? $method : 'GET';

    return "curl -s -X {$escapedMethod} -f {$escapedUrl} > /dev/null 2>&1 || wget -q -O- {$escapedUrl} > /dev/null 2>&1 || python3 -c \"import urllib.request; urllib.request.urlopen('{$pythonUrl}')\" || { ( ! command -v curl && ! command -v wget && ! command -v python3 ) > /dev/null 2>&1 && node -e \"fetch('{$nodeUrl}',{method:'{$nodeMethod}',redirect:'manual'}).then(r=>{console.log('HTTP '+r.status);process.exit(r.status<400?0:1)},e=>{console.log(String(e.cause||e));process.exit(1)})\"; } || exit 1";
}

function normalizeComposeHealthcheck(array $service): array
{
    $healthcheck = data_get($service, 'healthcheck');
    if (! is_array($healthcheck)) {
        return $service;
    }

    $test = data_get($healthcheck, 'test');
    if ($test === null) {
        return $service;
    }

    $testString = is_array($test) ? implode(' ', array_map('strval', $test)) : (string) $test;

    if (! str($testString)->upper()->contains(['CURL', 'WGET', 'HTTP://', 'HTTPS://'])) {
        return $service;
    }

    if (str_contains($testString, 'python3 -c') || str_contains($testString, 'urllib.request')) {
        return $service;
    }

    $url = extractHttpHealthcheckUrl($test);
    if ($url === null) {
        return $service;
    }

    $service['healthcheck']['test'] = ['CMD-SHELL', buildHttpHealthcheckShell($url)];

    return $service;
}

function ensureComposeApplicationHealthcheck(array $service): array
{
    if (data_get($service, 'exclude_from_hc')) {
        return $service;
    }

    $port = inferComposeServicePort($service);
    $existingTest = data_get($service, 'healthcheck.test');

    if ($existingTest !== null) {
        return normalizeComposeHealthcheck($service);
    }

    if ($port === null) {
        return $service;
    }

    $service['healthcheck'] = array_merge([
        'interval' => '30s',
        'timeout' => '10s',
        'retries' => 3,
        'start_period' => '60s',
    ], data_get($service, 'healthcheck', []), [
        'test' => ['CMD-SHELL', buildHttpHealthcheckShell("http://127.0.0.1:{$port}/")],
    ]);

    return $service;
}

/**
 * Weblines (CAP-1): a git app on the docker-compose build pack runs within
 * its plan. The engine writes limits_* only for single-container apps; for a
 * compose app it ignored them, so the customer's containers ran uncapped.
 * The plan is split across the compose services by weight — caches 1,
 * datastores 2, everything else 3 — the same rule the portal uses for its
 * bundled catalog stacks (paas-portal src/lib/catalog/stack-limits.ts).
 * A service's own lower limit is kept. An app without limits (limits "0",
 * i.e. not created by the portal) is left alone.
 */
function composeMemoryToMb(mixed $value): ?int
{
    if (is_int($value) || is_float($value)) {
        // A bare number in compose is bytes.
        return $value > 0 ? (int) floor($value / 1048576) : null;
    }
    if (! is_string($value) || ! preg_match('/^\s*(\d+(?:\.\d+)?)\s*([bkmg]?)b?\s*$/i', $value, $m)) {
        return null;
    }
    $n = (float) $m[1];
    $mb = match (strtolower($m[2])) {
        'g' => $n * 1024,
        'm' => $n,
        'k' => $n / 1024,
        default => $n / 1048576,
    };

    return $mb > 0 ? (int) floor($mb) : null;
}

function composeServiceWeight(mixed $image): int
{
    $name = is_string($image) ? $image : '';
    if (preg_match('/(^|\/)(redis|valkey|keydb|memcached|dragonfly)([:@]|$)/i', $name)) {
        return 1;
    }
    if (preg_match('/(^|\/)(postgres|postgis|pgvector|timescaledb|mysql|mariadb|mongo|clickhouse|rabbitmq)([:@-]|$)/i', $name)) {
        return 2;
    }

    return 3;
}

/**
 * @param  array<string, mixed>  $services  compose `services`
 * @return array{0: array<string, mixed>, 1: array<string, array{memory_mb?: int, cpus?: float}>}
 */
function applyComposePackLimits(array $services, mixed $limitsMemory, mixed $limitsCpus): array
{
    $packMb = composeMemoryToMb($limitsMemory);
    $packCpus = is_numeric($limitsCpus) ? (float) $limitsCpus : 0.0;
    $names = array_keys(array_filter($services, 'is_array'));
    if (($packMb === null && $packCpus <= 0) || $names === []) {
        return [$services, []];
    }

    $weights = [];
    foreach ($names as $name) {
        $weights[$name] = composeServiceWeight($services[$name]['image'] ?? null);
    }
    $total = array_sum($weights);
    $applied = [];
    foreach ($names as $name) {
        $service = $services[$name];
        $share = $weights[$name] / $total;
        $limit = [];

        if ($packMb !== null) {
            $memory = max(32, (int) floor($packMb * $share));
            $declared = composeMemoryToMb($service['mem_limit'] ?? ($service['deploy']['resources']['limits']['memory'] ?? null));
            if ($declared !== null && $declared < $memory) {
                $memory = $declared;
            }
            $service['mem_limit'] = "{$memory}m";
            // No swap, like a single-container app the portal creates.
            $service['memswap_limit'] = "{$memory}m";
            // The service's own reservation, capped at its limit; else half of it.
            $reservation = composeMemoryToMb($service['deploy']['resources']['reservations']['memory'] ?? ($service['mem_reservation'] ?? null));
            $reservation = $reservation === null ? max(32, intdiv($memory, 2)) : min($reservation, $memory);
            $service['mem_reservation'] = "{$reservation}m";
            // Compose refuses flat and deploy.resources values that differ.
            if (isset($service['deploy']['resources']['limits']['memory'])) {
                $service['deploy']['resources']['limits']['memory'] = "{$memory}M";
            }
            if (isset($service['deploy']['resources']['reservations']['memory'])) {
                $service['deploy']['resources']['reservations']['memory'] = "{$reservation}M";
            }
            $limit['memory_mb'] = $memory;
        }

        if ($packCpus > 0) {
            $cpus = max(0.01, floor($packCpus * $share * 100) / 100);
            $declaredCpus = $service['cpus'] ?? ($service['deploy']['resources']['limits']['cpus'] ?? null);
            if (is_numeric($declaredCpus) && (float) $declaredCpus > 0 && (float) $declaredCpus < $cpus) {
                $cpus = (float) $declaredCpus;
            }
            $service['cpus'] = $cpus;
            if (isset($service['deploy']['resources']['limits']['cpus'])) {
                $service['deploy']['resources']['limits']['cpus'] = (string) $cpus;
            }
            $limit['cpus'] = $cpus;
        }

        $services[$name] = $service;
        $applied[$name] = $limit;
    }

    return [$services, $applied];
}

/**
 * Weblines (SEC-1): a customer's docker-compose file must not reach outside
 * its own app. The engine runs the file as written, so `privileged`, host
 * mounts, `network_mode: host`, joining the engine's network, custom proxy
 * labels and the like would hand a customer the host and every other tenant.
 * The file is checked against an allowlist before parsing (on the content
 * being deployed, so a later git push cannot slip past a create-time check);
 * anything else fails the deploy with a plain reason. Values may be
 * `${VAR}`-interpolated from env vars the customer controls, so paths and
 * names that matter must be literal.
 *
 * @return list<string> violations, empty when the file is allowed
 */
function composeSecurityViolations(mixed $compose): array
{
    if (is_string($compose)) {
        try {
            $compose = Yaml::parse($compose);
        } catch (\Throwable) {
            return []; // The parser reports invalid YAML itself.
        }
    }
    if (! is_array($compose)) {
        return [];
    }

    $v = [];
    $topAllowed = ['version', 'name', 'services', 'volumes', 'networks', 'configs', 'secrets'];
    foreach (array_keys($compose) as $key) {
        if (! in_array($key, $topAllowed, true) && ! str_starts_with((string) $key, 'x-')) {
            $v[] = "top-level `{$key}` is not allowed";
        }
    }

    $declaredNetworks = [];
    foreach ((array) ($compose['networks'] ?? []) as $name => $network) {
        $declaredNetworks[] = (string) $name;
        foreach (array_keys((array) $network) as $key) {
            if (! in_array($key, ['driver', 'labels', 'internal', 'attachable'], true)) {
                $v[] = "network `{$name}`: `{$key}` is not allowed";
            }
        }
        if (isset($network['driver']) && $network['driver'] !== 'bridge') {
            $v[] = "network `{$name}`: only the bridge driver is allowed";
        }
        $v = array_merge($v, composeLabelViolations($network['labels'] ?? null, "network `{$name}`"));
    }

    foreach ((array) ($compose['volumes'] ?? []) as $name => $volume) {
        foreach (array_keys((array) $volume) as $key) {
            if (! in_array($key, ['name', 'labels', 'driver'], true)) {
                $v[] = "volume `{$name}`: `{$key}` is not allowed";
            }
        }
        if (isset($volume['driver']) && $volume['driver'] !== 'local') {
            $v[] = "volume `{$name}`: only the local driver is allowed";
        }
    }

    foreach (['secrets', 'configs'] as $section) {
        foreach ((array) ($compose[$section] ?? []) as $name => $item) {
            foreach ((array) $item as $key => $value) {
                if (! in_array($key, ['file', 'environment', 'content'], true)) {
                    $v[] = "{$section} `{$name}`: `{$key}` is not allowed";
                } elseif ($key === 'file' && ! composeIsRepoPath($value)) {
                    $v[] = "{$section} `{$name}`: file must be a path inside the repository";
                }
            }
        }
    }

    foreach ((array) ($compose['services'] ?? []) as $name => $service) {
        if (is_array($service)) {
            $v = array_merge($v, composeServiceViolations((string) $name, $service, $declaredNetworks));
        }
    }

    return array_values(array_unique($v));
}

/** @return list<string> */
function composeServiceViolations(string $name, array $service, array $declaredNetworks): array
{
    static $allowed = [
        'image', 'build', 'command', 'entrypoint', 'environment', 'env_file', 'expose', 'ports',
        'volumes', 'tmpfs', 'depends_on', 'links', 'restart', 'healthcheck', 'labels', 'working_dir',
        'user', 'group_add', 'hostname', 'container_name', 'stop_signal', 'stop_grace_period', 'tty',
        'stdin_open', 'init', 'read_only', 'deploy', 'mem_limit', 'mem_reservation', 'memswap_limit',
        'cpus', 'cpu_shares', 'cpu_quota', 'cpu_period', 'shm_size', 'ulimits', 'pids_limit',
        'networks', 'extra_hosts', 'dns', 'dns_search', 'platform', 'pull_policy', 'secrets', 'configs',
        'profiles', 'scale', 'volumes_from', 'attach', 'annotations', 'develop',
        // Hardening only: dropping capabilities never adds any (emperor-leather, 2026-12-11).
        'cap_drop',
    ];
    $v = [];
    $at = "service `{$name}`";
    foreach (array_keys($service) as $key) {
        if ($key === 'security_opt') {
            continue; // checked by value below
        }
        if (! in_array($key, $allowed, true) && ! str_starts_with((string) $key, 'x-')) {
            $v[] = "{$at}: `{$key}` is not allowed";
        }
    }

    // security_opt only to give up privileges: `no-new-privileges`. Anything
    // else (apparmor/seccomp unconfined, label:disable) loosens the sandbox.
    if (array_key_exists('security_opt', $service)) {
        foreach ((array) $service['security_opt'] as $opt) {
            if (! in_array(strtolower(trim((string) $opt)), ['no-new-privileges', 'no-new-privileges:true', 'no-new-privileges=true'], true)) {
                $v[] = "{$at}: `security_opt` may only set no-new-privileges";
            }
        }
    }

    $v = array_merge($v, composeLabelViolations($service['labels'] ?? null, $at));
    $v = array_merge($v, composeLabelViolations($service['deploy']['labels'] ?? null, $at));
    foreach (array_keys((array) ($service['deploy'] ?? [])) as $key) {
        if (! in_array($key, ['resources', 'restart_policy', 'replicas', 'labels'], true)) {
            $v[] = "{$at}: `deploy.{$key}` is not allowed";
        }
    }
    foreach (array_keys((array) ($service['deploy']['resources']['reservations'] ?? [])) as $key) {
        if ($key !== 'memory' && $key !== 'cpus') {
            $v[] = "{$at}: `deploy.resources.reservations.{$key}` is not allowed";
        }
    }

    $build = $service['build'] ?? null;
    if (is_string($build) && ! composeIsRepoPath($build)) {
        $v[] = "{$at}: build context must be a path inside the repository";
    } elseif (is_array($build)) {
        foreach ($build as $key => $value) {
            if (! in_array($key, ['context', 'dockerfile', 'dockerfile_inline', 'args', 'target', 'labels', 'cache_from', 'shm_size', 'secrets'], true)) {
                $v[] = "{$at}: `build.{$key}` is not allowed";
            } elseif (in_array($key, ['context', 'dockerfile'], true) && ! composeIsRepoPath($value)) {
                $v[] = "{$at}: `build.{$key}` must be a path inside the repository";
            }
        }
    }

    foreach ((array) ($service['env_file'] ?? []) as $file) {
        $path = is_array($file) ? ($file['path'] ?? null) : $file;
        if (! composeIsRepoPath($path)) {
            $v[] = "{$at}: env_file must be a path inside the repository";
        }
    }

    foreach ((array) ($service['volumes'] ?? []) as $volume) {
        if ($reason = composeVolumeViolation($volume)) {
            $v[] = "{$at}: volume {$reason}";
        }
    }

    foreach ((array) ($service['volumes_from'] ?? []) as $from) {
        if (! is_string($from) || str_starts_with($from, 'container:') || str_contains($from, '$')) {
            $v[] = "{$at}: volumes_from may only name another service in this file";
        }
    }

    $networks = $service['networks'] ?? [];
    $networkNames = array_is_list((array) $networks) ? (array) $networks : array_keys((array) $networks);
    foreach ($networkNames as $network) {
        if (! is_string($network) || ($network !== 'default' && ! in_array($network, $declaredNetworks, true))) {
            $v[] = "{$at}: network `{$network}` must be declared in this file";
        }
    }
    if (! array_is_list((array) $networks)) {
        foreach ((array) $networks as $network => $options) {
            foreach (array_keys((array) $options) as $key) {
                if ($key !== 'aliases') {
                    $v[] = "{$at}: `networks.{$network}.{$key}` is not allowed";
                }
            }
        }
    }

    return $v;
}

/** Proxy and engine labels belong to the platform (routing, ownership, metering). */
function composeLabelViolations(mixed $labels, string $at): array
{
    if (! is_array($labels)) {
        return [];
    }
    $keys = array_is_list($labels)
        ? array_map(fn ($l) => explode('=', (string) $l, 2)[0], $labels)
        : array_map('strval', array_keys($labels));
    $v = [];
    foreach ($keys as $key) {
        $k = strtolower(trim($key));
        if (str_contains($k, '$') || preg_match('/^(traefik|caddy|coolify|com\.docker\.)/', $k)) {
            $v[] = "{$at}: label `{$key}` is reserved for the platform";
        }
    }

    return $v;
}

/** A relative path that stays inside the repository, written literally. */
function composeIsRepoPath(mixed $path): bool
{
    if (! is_string($path) || $path === '' || str_contains($path, '$')) {
        return false;
    }
    if (str_starts_with($path, '/') || str_starts_with($path, '~') || str_contains($path, '://') || str_contains($path, '\\')) {
        return false;
    }

    return ! in_array('..', explode('/', $path), true);
}

/** Null when the volume entry is allowed, else the reason. */
function composeVolumeViolation(mixed $volume): ?string
{
    if (is_string($volume)) {
        $parts = explode(':', $volume);
        if (count($parts) === 1) {
            return str_contains($volume, '$') ? "`{$volume}` must be literal" : null; // anonymous volume
        }
        $source = $parts[0];
        if (str_starts_with($source, '.')) {
            return composeIsRepoPath($source) ? null : "`{$volume}`: host paths must stay inside the app";
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $source)) {
            return null; // named volume, prefixed per app by the parser
        }

        return "`{$volume}`: only named volumes and ./relative paths are allowed";
    }
    if (! is_array($volume)) {
        return 'entry is invalid';
    }
    $type = $volume['type'] ?? 'volume';
    $source = $volume['source'] ?? null;
    if (isset($volume['bind']['propagation'])) {
        return 'bind propagation is not allowed';
    }
    if ($type === 'tmpfs') {
        return null;
    }
    if ($type === 'bind') {
        return is_string($source) && str_starts_with($source, '.') && composeIsRepoPath($source)
            ? null : 'bind source must be a ./relative path inside the app';
    }
    if ($type === 'volume') {
        return $source === null || (is_string($source) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $source))
            ? null : 'volume source must be a literal name';
    }

    return "type `{$type}` is not allowed";
}

/**
 * Weblines (SEC-1): hardening after parsing. Published host ports become
 * `expose` (the proxy reaches the container on its network; a published port
 * would bypass it and could squat on the database public-port range), and
 * every service gets a process cap so one fork bomb cannot starve the host.
 *
 * @return array{0: array<string, mixed>, 1: list<string>} services, log lines
 */
function hardenComposeServices(array $services, int $pidsLimit = WEBLINES_PIDS_LIMIT): array
{
    $log = [];
    foreach ($services as $name => $service) {
        if (! is_array($service)) {
            continue;
        }
        if (! empty($service['ports'])) {
            $expose = (array) ($service['expose'] ?? []);
            foreach ((array) $service['ports'] as $port) {
                $target = is_array($port) ? ($port['target'] ?? null) : composeContainerPort((string) $port);
                if ($target !== null && $target !== '') {
                    $expose[] = (string) $target;
                }
            }
            $service['expose'] = array_values(array_unique($expose));
            unset($service['ports']);
            $log[] = "{$name}: published ports are not allowed; exposed to the proxy instead.";
        }
        $declared = $service['pids_limit'] ?? null;
        $service['pids_limit'] = is_numeric($declared) && (int) $declared > 0 ? min((int) $declared, $pidsLimit) : $pidsLimit;
        $services[$name] = $service;
    }

    return [$services, $log];
}

/** "8080:80/tcp" → "80", "127.0.0.1:8080:80" → "80", "3000" → "3000". */
function composeContainerPort(string $port): ?string
{
    $port = preg_replace('#/(tcp|udp|sctp)$#i', '', trim($port));
    $parts = explode(':', $port);

    return end($parts) ?: null;
}

function fqdnLabelsForTraefik(string $uuid, Collection $domains, bool $is_force_https_enabled = false, $onlyPort = null, ?Collection $serviceLabels = null, ?bool $is_gzip_enabled = true, ?bool $is_stripprefix_enabled = true, ?string $service_name = null, bool $generate_unique_uuid = false, ?string $image = null, string $redirect_direction = 'both', bool $is_http_basic_auth_enabled = false, ?string $http_basic_auth_username = null, ?string $http_basic_auth_password = null, ProxySslMode $proxy_ssl_mode = ProxySslMode::Letsencrypt, ?array $manual_ssl_hosts = null)
{
    $labels = collect([]);
    $labels->push('traefik.enable=true');
    if ($is_gzip_enabled) {
        $labels->push('traefik.http.middlewares.gzip.compress=true');
    }
    $labels->push('traefik.http.middlewares.redirect-to-https.redirectscheme.scheme=https');

    $is_http_basic_auth_enabled = $is_http_basic_auth_enabled && $http_basic_auth_username !== null && $http_basic_auth_password !== null;
    $http_basic_auth_label = "http-basic-auth-{$uuid}";
    if ($is_http_basic_auth_enabled) {
        $hashedPassword = password_hash($http_basic_auth_password, PASSWORD_BCRYPT, ['cost' => 10]);
    }

    if ($is_http_basic_auth_enabled) {
        $labels->push("traefik.http.middlewares.{$http_basic_auth_label}.basicauth.users={$http_basic_auth_username}:{$hashedPassword}");
    }

    $middlewares_from_labels = collect([]);

    if ($serviceLabels) {
        $middlewares_from_labels = $serviceLabels->map(function ($item) {
            // Handle array values from YAML parsing (e.g., "traefik.enable: true" becomes an array)
            if (is_array($item)) {
                // Convert array to string format "key=value"
                $key = collect($item)->keys()->first();
                $value = collect($item)->values()->first();
                $item = "$key=$value";
            }
            if (! is_string($item)) {
                return null;
            }
            if (preg_match('/traefik\.http\.middlewares\.(.*?)(\.|$)/', $item, $matches)) {
                return $matches[1];
            }
            if (preg_match('/coolify\.traefik\.middlewares=(.*)/', $item, $matches)) {
                return explode(',', $matches[1]);
            }

            return null;
        })->flatten()
            ->filter()
            ->unique();
    }
    foreach ($domains as $loop => $domain) {
        try {
            if ($generate_unique_uuid) {
                $uuid = new Cuid2;
            }

            $url = Url::fromString($domain);
            $host = $url->getHost();
            $path = $url->getPath();
            $schema = $url->getScheme();
            $port = $url->getPort();
            if ($proxy_ssl_mode === ProxySslMode::Manual && $manual_ssl_hosts !== null && $schema === 'https') {
                if (! in_array($host, $manual_ssl_hosts, true)) {
                    $schema = 'http';
                }
            }
            if (is_null($port) && ! is_null($onlyPort)) {
                $port = $onlyPort;
            }
            $http_label = "http-{$loop}-{$uuid}";
            $https_label = "https-{$loop}-{$uuid}";
            if ($service_name) {
                $http_label = "http-{$loop}-{$uuid}-{$service_name}";
                $https_label = "https-{$loop}-{$uuid}-{$service_name}";
            }
            if (str($image)->contains('ghost')) {
                $labels->push("traefik.http.middlewares.redir-ghost-{$uuid}.redirectregex.regex=^{$path}/(.*)");
                $labels->push("traefik.http.middlewares.redir-ghost-{$uuid}.redirectregex.replacement=/$1");
                $labels->push("caddy_{$loop}.handle_path.{$loop}_redir-ghost-{$uuid}.handler=rewrite");
                $labels->push("caddy_{$loop}.handle_path.{$loop}_redir-ghost-{$uuid}.rewrite.regexp=^{$path}/(.*)");
                $labels->push("caddy_{$loop}.handle_path.{$loop}_redir-ghost-{$uuid}.rewrite.replacement=/$1");
            }

            $to_www_name = "{$loop}-{$uuid}-to-www";
            $to_non_www_name = "{$loop}-{$uuid}-to-non-www";
            $redirect_to_non_www = [
                "traefik.http.middlewares.{$to_non_www_name}.redirectregex.regex=^(http|https)://www\.(.+)",
                "traefik.http.middlewares.{$to_non_www_name}.redirectregex.replacement=\${1}://\${2}",
                "traefik.http.middlewares.{$to_non_www_name}.redirectregex.permanent=false",
            ];
            $redirect_to_www = [
                "traefik.http.middlewares.{$to_www_name}.redirectregex.regex=^(http|https)://(?:www\.)?(.+)",
                "traefik.http.middlewares.{$to_www_name}.redirectregex.replacement=\${1}://www.\${2}",
                "traefik.http.middlewares.{$to_www_name}.redirectregex.permanent=false",
            ];
            if ($schema === 'https' && $proxy_ssl_mode !== ProxySslMode::Off) {
                // Set labels for https
                $labels->push("traefik.http.routers.{$https_label}.rule=Host(`{$host}`) && PathPrefix(`{$path}`)");
                $labels->push("traefik.http.routers.{$https_label}.entryPoints=https");
                if ($port) {
                    $labels->push("traefik.http.routers.{$https_label}.service={$https_label}");
                    $labels->push("traefik.http.services.{$https_label}.loadbalancer.server.port=$port");
                }
                if ($path !== '/') {
                    // Middleware handling
                    $middlewares = collect([]);
                    if ($is_stripprefix_enabled && ! str($image)->contains('ghost')) {
                        $labels->push("traefik.http.middlewares.{$https_label}-stripprefix.stripprefix.prefixes={$path}");
                        $middlewares->push("{$https_label}-stripprefix");
                    }
                    if ($is_gzip_enabled) {
                        $middlewares->push('gzip');
                    }
                    if (str($image)->contains('ghost')) {
                        $middlewares->push("redir-ghost-{$uuid}");
                    }
                    if ($redirect_direction === 'non-www' && str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_non_www);
                        $middlewares->push($to_non_www_name);
                    }
                    if ($redirect_direction === 'www' && ! str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_www);
                        $middlewares->push($to_www_name);
                    }
                    if ($is_http_basic_auth_enabled) {
                        $middlewares->push($http_basic_auth_label);
                    }
                    $middlewares_from_labels->each(function ($middleware_name) use ($middlewares) {
                        $middlewares->push($middleware_name);
                    });
                    if ($middlewares->isNotEmpty()) {
                        $middlewares = $middlewares->join(',');
                        $labels->push("traefik.http.routers.{$https_label}.middlewares={$middlewares}");
                    }
                } else {
                    $middlewares = collect([]);
                    if ($is_gzip_enabled) {
                        $middlewares->push('gzip');
                    }
                    if (str($image)->contains('ghost')) {
                        $middlewares->push("redir-ghost-{$uuid}");
                    }
                    if ($redirect_direction === 'non-www' && str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_non_www);
                        $middlewares->push($to_non_www_name);
                    }
                    if ($redirect_direction === 'www' && ! str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_www);
                        $middlewares->push($to_www_name);
                    }
                    if ($is_http_basic_auth_enabled) {
                        $middlewares->push($http_basic_auth_label);
                    }
                    $middlewares_from_labels->each(function ($middleware_name) use ($middlewares) {
                        $middlewares->push($middleware_name);
                    });
                    if ($middlewares->isNotEmpty()) {
                        $middlewares = $middlewares->join(',');
                        $labels->push("traefik.http.routers.{$https_label}.middlewares={$middlewares}");
                    }
                }
                $labels->push("traefik.http.routers.{$https_label}.tls=true");
                if ($proxy_ssl_mode->usesLetsEncrypt()) {
                    $labels->push("traefik.http.routers.{$https_label}.tls.certresolver=letsencrypt");
                }

                // Set labels for http (redirect to https)
                $labels->push("traefik.http.routers.{$http_label}.rule=Host(`{$host}`) && PathPrefix(`{$path}`)");
                $labels->push("traefik.http.routers.{$http_label}.entryPoints=http");
                if ($port) {
                    $labels->push("traefik.http.services.{$http_label}.loadbalancer.server.port=$port");
                    $labels->push("traefik.http.routers.{$http_label}.service={$http_label}");
                }
                if ($is_force_https_enabled) {
                    $labels->push("traefik.http.routers.{$http_label}.middlewares=redirect-to-https");
                }
            } else {
                // Set labels for http
                $labels->push("traefik.http.routers.{$http_label}.rule=Host(`{$host}`) && PathPrefix(`{$path}`)");
                $labels->push("traefik.http.routers.{$http_label}.entryPoints=http");
                if ($port) {
                    $labels->push("traefik.http.services.{$http_label}.loadbalancer.server.port=$port");
                    $labels->push("traefik.http.routers.{$http_label}.service={$http_label}");
                }
                if ($path !== '/') {
                    $middlewares = collect([]);
                    if ($is_stripprefix_enabled && ! str($image)->contains('ghost')) {
                        $labels->push("traefik.http.middlewares.{$http_label}-stripprefix.stripprefix.prefixes={$path}");
                        $middlewares->push("{$http_label}-stripprefix");
                    }
                    if ($is_gzip_enabled) {
                        $middlewares->push('gzip');
                    }
                    if (str($image)->contains('ghost')) {
                        $middlewares->push("redir-ghost-{$uuid}");
                    }
                    if ($redirect_direction === 'non-www' && str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_non_www);
                        $middlewares->push($to_non_www_name);
                    }
                    if ($redirect_direction === 'www' && ! str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_www);
                        $middlewares->push($to_www_name);
                    }
                    if ($is_http_basic_auth_enabled) {
                        $middlewares->push($http_basic_auth_label);
                    }
                    $middlewares_from_labels->each(function ($middleware_name) use ($middlewares) {
                        $middlewares->push($middleware_name);
                    });
                    if ($middlewares->isNotEmpty()) {
                        $middlewares = $middlewares->join(',');
                        $labels->push("traefik.http.routers.{$http_label}.middlewares={$middlewares}");
                    }
                } else {
                    $middlewares = collect([]);
                    if ($is_gzip_enabled) {
                        $middlewares->push('gzip');
                    }
                    if (str($image)->contains('ghost')) {
                        $middlewares->push("redir-ghost-{$uuid}");
                    }
                    if ($redirect_direction === 'non-www' && str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_non_www);
                        $middlewares->push($to_non_www_name);
                    }
                    if ($redirect_direction === 'www' && ! str($host)->startsWith('www.')) {
                        $labels = $labels->merge($redirect_to_www);
                        $middlewares->push($to_www_name);
                    }
                    if ($is_http_basic_auth_enabled) {
                        $middlewares->push($http_basic_auth_label);
                    }
                    $middlewares_from_labels->each(function ($middleware_name) use ($middlewares) {
                        $middlewares->push($middleware_name);
                    });
                    if ($middlewares->isNotEmpty()) {
                        $middlewares = $middlewares->join(',');
                        $labels->push("traefik.http.routers.{$http_label}.middlewares={$middlewares}");
                    }
                }
            }
        } catch (Throwable) {
            continue;
        }
    }

    return $labels->sort();
}
function generateLabelsApplication(Application $application, ?ApplicationPreview $preview = null): array
{
    $ports = $application->settings->is_static ? [80] : $application->ports_exposes_array;
    $onlyPort = null;
    if (count($ports) > 0) {
        $onlyPort = $ports[0];
    }
    $pull_request_id = data_get($preview, 'pull_request_id', 0);
    $appUuid = $application->uuid;
    if ($pull_request_id !== 0) {
        $appUuid = $appUuid.'-pr-'.$pull_request_id;
    }
    $proxySslMode = applicationEffectiveProxySslMode($application);
    $manualSslHosts = $proxySslMode === ProxySslMode::Manual ? $application->manualSslHosts() : null;
    $labels = collect([]);
    if ($pull_request_id === 0) {
        if ($application->fqdn) {
            $domains = str(data_get($application, 'fqdn'))->explode(',');
            $shouldGenerateLabelsExactly = $application->destination->server->settings->generate_exact_labels;
            if ($shouldGenerateLabelsExactly) {
                switch ($application->destination->server->proxyType()) {
                    case ProxyTypes::TRAEFIK->value:
                        $labels = $labels->merge(fqdnLabelsForTraefik(
                            uuid: $appUuid,
                            domains: $domains,
                            onlyPort: $onlyPort,
                            is_force_https_enabled: $application->isForceHttpsEnabled(),
                            is_gzip_enabled: $application->isGzipEnabled(),
                            is_stripprefix_enabled: $application->isStripprefixEnabled(),
                            redirect_direction: $application->redirect,
                            is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                            http_basic_auth_username: $application->http_basic_auth_username,
                            http_basic_auth_password: $application->http_basic_auth_password,
                            proxy_ssl_mode: $proxySslMode,
                            manual_ssl_hosts: $manualSslHosts,
                        ));
                        break;
                    case ProxyTypes::CADDY->value:
                        $labels = $labels->merge(fqdnLabelsForCaddy(
                            network: $application->destination->network,
                            uuid: $appUuid,
                            domains: $domains,
                            onlyPort: $onlyPort,
                            is_force_https_enabled: $application->isForceHttpsEnabled(),
                            is_gzip_enabled: $application->isGzipEnabled(),
                            is_stripprefix_enabled: $application->isStripprefixEnabled(),
                            redirect_direction: $application->redirect,
                            is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                            http_basic_auth_username: $application->http_basic_auth_username,
                            http_basic_auth_password: $application->http_basic_auth_password,
                        ));
                        break;
                }
            } else {
                $labels = $labels->merge(fqdnLabelsForTraefik(
                    uuid: $appUuid,
                    domains: $domains,
                    onlyPort: $onlyPort,
                    is_force_https_enabled: $application->isForceHttpsEnabled(),
                    is_gzip_enabled: $application->isGzipEnabled(),
                    is_stripprefix_enabled: $application->isStripprefixEnabled(),
                    redirect_direction: $application->redirect,
                    is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                    http_basic_auth_username: $application->http_basic_auth_username,
                    http_basic_auth_password: $application->http_basic_auth_password,
                    proxy_ssl_mode: $proxySslMode,
                    manual_ssl_hosts: $manualSslHosts,
                ));
                $labels = $labels->merge(fqdnLabelsForCaddy(
                    network: $application->destination->network,
                    uuid: $appUuid,
                    domains: $domains,
                    onlyPort: $onlyPort,
                    is_force_https_enabled: $application->isForceHttpsEnabled(),
                    is_gzip_enabled: $application->isGzipEnabled(),
                    is_stripprefix_enabled: $application->isStripprefixEnabled(),
                    redirect_direction: $application->redirect,
                    is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                    http_basic_auth_username: $application->http_basic_auth_username,
                    http_basic_auth_password: $application->http_basic_auth_password,
                ));
            }
        }
    } else {
        if (data_get($preview, 'fqdn')) {
            $domains = str(data_get($preview, 'fqdn'))->explode(',');
        } else {
            $domains = collect([]);
        }
        $shouldGenerateLabelsExactly = $application->destination->server->settings->generate_exact_labels;
        if ($shouldGenerateLabelsExactly) {
            switch ($application->destination->server->proxyType()) {
                case ProxyTypes::TRAEFIK->value:
                    $labels = $labels->merge(fqdnLabelsForTraefik(
                        uuid: $appUuid,
                        domains: $domains,
                        onlyPort: $onlyPort,
                        is_force_https_enabled: $application->isForceHttpsEnabled(),
                        is_gzip_enabled: $application->isGzipEnabled(),
                        is_stripprefix_enabled: $application->isStripprefixEnabled(),
                        is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                        http_basic_auth_username: $application->http_basic_auth_username,
                        http_basic_auth_password: $application->http_basic_auth_password,
                        proxy_ssl_mode: $proxySslMode,
                        manual_ssl_hosts: $manualSslHosts,
                    ));
                    break;
                case ProxyTypes::CADDY->value:
                    $labels = $labels->merge(fqdnLabelsForCaddy(
                        network: $application->destination->network,
                        uuid: $appUuid,
                        domains: $domains,
                        onlyPort: $onlyPort,
                        is_force_https_enabled: $application->isForceHttpsEnabled(),
                        is_gzip_enabled: $application->isGzipEnabled(),
                        is_stripprefix_enabled: $application->isStripprefixEnabled(),
                        is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                        http_basic_auth_username: $application->http_basic_auth_username,
                        http_basic_auth_password: $application->http_basic_auth_password,
                    ));
                    break;
            }
        } else {
            $labels = $labels->merge(fqdnLabelsForTraefik(
                uuid: $appUuid,
                domains: $domains,
                onlyPort: $onlyPort,
                is_force_https_enabled: $application->isForceHttpsEnabled(),
                is_gzip_enabled: $application->isGzipEnabled(),
                is_stripprefix_enabled: $application->isStripprefixEnabled(),
                is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                http_basic_auth_username: $application->http_basic_auth_username,
                http_basic_auth_password: $application->http_basic_auth_password,
                proxy_ssl_mode: $proxySslMode,
                manual_ssl_hosts: $manualSslHosts,
            ));
            $labels = $labels->merge(fqdnLabelsForCaddy(
                network: $application->destination->network,
                uuid: $appUuid,
                domains: $domains,
                onlyPort: $onlyPort,
                is_force_https_enabled: $application->isForceHttpsEnabled(),
                is_gzip_enabled: $application->isGzipEnabled(),
                is_stripprefix_enabled: $application->isStripprefixEnabled(),
                is_http_basic_auth_enabled: $application->is_http_basic_auth_enabled,
                http_basic_auth_username: $application->http_basic_auth_username,
                http_basic_auth_password: $application->http_basic_auth_password,
            ));
        }
    }

    return $labels->all();
}

function isDatabaseImage(?string $image = null, ?array $serviceConfig = null)
{
    if (is_null($image)) {
        return false;
    }

    $image = str($image);
    if ($image->contains(':')) {
        $image = str($image);
    } else {
        $image = str($image)->append(':latest');
    }
    $imageName = $image->before(':');

    // Extract base image name (ignore registry prefix)
    // Examples:
    //   docker.io/library/postgres -> postgres
    //   ghcr.io/postgrest/postgrest -> postgrest
    //   postgres -> postgres
    //   postgrest/postgrest -> postgrest
    $baseImageName = $imageName;
    if (str($imageName)->contains('/')) {
        $baseImageName = str($imageName)->afterLast('/');
    }

    // Check if base image name exactly matches a known database image
    $isKnownDatabase = false;
    foreach (DATABASE_DOCKER_IMAGES as $database_docker_image) {
        // Extract base name from database pattern for comparison
        $databaseBaseName = str($database_docker_image)->contains('/')
            ? str($database_docker_image)->afterLast('/')
            : $database_docker_image;

        if ($baseImageName == $databaseBaseName) {
            $isKnownDatabase = true;
            break;
        }
    }

    // If no database pattern found, it's definitely not a database
    if (! $isKnownDatabase) {
        return false;
    }

    // If we have service configuration, use additional context to make better decisions
    if (! is_null($serviceConfig)) {
        return isDatabaseImageWithContext($imageName, $serviceConfig);
    }

    // Fallback to original behavior for backward compatibility
    return $isKnownDatabase;
}

function isDatabaseImageWithContext(string $imageName, array $serviceConfig): bool
{
    // Known application images that contain database names but are not databases
    $knownApplicationPatterns = [
        // SuperTokens authentication
        'supertokens/supertokens-mysql',
        'supertokens/supertokens-postgresql',
        'supertokens/supertokens-mongodb',
        'registry.supertokens.io/supertokens/supertokens-mysql',
        'registry.supertokens.io/supertokens/supertokens-postgresql',
        'registry.supertokens.io/supertokens/supertokens-mongodb',
        'registry.supertokens.io/supertokens',

        // Analytics and BI tools
        'metabase/metabase', // Uses databases but is not a database
        'amancevice/superset', // Uses databases but is not a database
        'nocodb/nocodb', // Uses databases but is not a database
        'ghcr.io/umami-software/umami', // Web analytics with postgresql variant

        // Secret management
        'infisical/infisical', // Secret management with postgres variant

        // Development tools
        'postgrest/postgrest', // REST API for PostgreSQL
        'supabase/postgres-meta', // PostgreSQL metadata API
        'bluewaveuptime/uptime_redis', // Uptime monitoring with Redis
    ];

    foreach ($knownApplicationPatterns as $pattern) {
        if (str($imageName)->contains($pattern)) {
            return false;
        }
    }

    // Check for database-like ports (common database ports indicate it's likely a database)
    $databasePorts = ['3306', '5432', '27017', '6379', '8086', '9200', '7687', '8123'];
    $ports = data_get($serviceConfig, 'ports', []);
    $hasStandardDbPort = false;

    if (is_array($ports)) {
        foreach ($ports as $port) {
            $portStr = is_string($port) ? $port : (string) $port;
            foreach ($databasePorts as $dbPort) {
                if (str($portStr)->contains($dbPort)) {
                    $hasStandardDbPort = true;
                    break 2;
                }
            }
        }
    }

    // Check environment variables for database-specific patterns
    $environment = data_get($serviceConfig, 'environment', []);
    $hasDbEnvVars = false;
    $hasAppEnvVars = false;

    if (is_array($environment)) {
        foreach ($environment as $env) {
            $envStr = is_string($env) ? $env : (string) $env;
            $envUpper = strtoupper($envStr);

            // Database-specific environment variables
            if (str($envUpper)->contains(['MYSQL_ROOT_PASSWORD', 'POSTGRES_PASSWORD', 'MONGO_INITDB_ROOT_PASSWORD', 'REDIS_PASSWORD'])) {
                $hasDbEnvVars = true;
            }

            // Application-specific environment variables
            if (str($envUpper)->contains(['SERVICE_FQDN', 'API_KEYS', 'APP_', 'APPLICATION_'])) {
                $hasAppEnvVars = true;
            }
        }
    }

    // Check healthcheck patterns
    $healthcheck = data_get($serviceConfig, 'healthcheck.test', []);
    $hasDbHealthcheck = false;
    $hasAppHealthcheck = false;

    if (is_array($healthcheck)) {
        $healthcheckStr = implode(' ', $healthcheck);
    } else {
        $healthcheckStr = is_string($healthcheck) ? $healthcheck : '';
    }

    if (! empty($healthcheckStr)) {
        $healthcheckUpper = strtoupper($healthcheckStr);

        // Database-specific healthcheck patterns
        if (str($healthcheckUpper)->contains(['PG_ISREADY', 'MYSQLADMIN PING', 'MONGO', 'REDIS-CLI PING'])) {
            $hasDbHealthcheck = true;
        }

        // Application-specific healthcheck patterns (HTTP endpoints)
        if (str($healthcheckUpper)->contains(['CURL', 'WGET', 'HTTP://', 'HTTPS://', '/HEALTH', '/API/', '/HELLO'])) {
            $hasAppHealthcheck = true;
        }
    }

    // Check if service depends on other database services
    $dependsOn = data_get($serviceConfig, 'depends_on', []);
    $dependsOnDatabases = false;

    if (is_array($dependsOn)) {
        foreach ($dependsOn as $serviceName => $config) {
            $serviceNameStr = is_string($serviceName) ? $serviceName : (string) $serviceName;
            if (str($serviceNameStr)->contains(['mysql', 'postgres', 'mongo', 'redis', 'mariadb'])) {
                $dependsOnDatabases = true;
                break;
            }
        }
    }

    // Decision logic:
    // 1. If it has app-specific patterns and depends on databases, it's likely an application
    if ($hasAppEnvVars && $dependsOnDatabases) {
        return false;
    }

    // 2. If it has HTTP healthchecks, it's likely an application
    if ($hasAppHealthcheck) {
        return false;
    }

    // 3. If it has standard database ports AND database healthchecks, it's likely a database
    if ($hasStandardDbPort && $hasDbHealthcheck) {
        return true;
    }

    // 4. If it has database environment variables, it's likely a database
    if ($hasDbEnvVars) {
        return true;
    }

    // 5. Default: if it depends on databases but doesn't have database characteristics, it's an application
    if ($dependsOnDatabases) {
        return false;
    }

    // 6. Fallback: assume it's a database if we can't determine otherwise
    return true;
}

function convertDockerRunToCompose(?string $custom_docker_run_options = null)
{
    $options = [];
    $compose_options = collect([]);
    preg_match_all('/(--\w+(?:-\w+)*)(?:\s|=)?([^\s-]+)?/', $custom_docker_run_options, $matches, PREG_SET_ORDER);
    $list_options = collect([
        '--cap-add',
        '--cap-drop',
        '--security-opt',
        '--sysctl',
        '--ulimit',
        '--device',
        '--shm-size',
        '--dns',
    ]);
    $mapping = collect([
        '--cap-add' => 'cap_add',
        '--cap-drop' => 'cap_drop',
        '--security-opt' => 'security_opt',
        '--sysctl' => 'sysctls',
        '--device' => 'devices',
        '--init' => 'init',
        '--ulimit' => 'ulimits',
        '--privileged' => 'privileged',
        '--ip' => 'ip',
        '--ip6' => 'ip6',
        '--shm-size' => 'shm_size',
        '--dns' => 'dns',
        '--gpus' => 'gpus',
        '--hostname' => 'hostname',
        '--entrypoint' => 'entrypoint',
    ]);
    foreach ($matches as $match) {
        $option = $match[1];
        if ($option === '--gpus') {
            $regexForParsingDeviceIds = '/device=([0-9A-Za-z-,]+)/';
            preg_match($regexForParsingDeviceIds, $custom_docker_run_options, $device_matches);
            $value = $device_matches[1] ?? 'all';
            $options[$option][] = $value;
            $options[$option] = array_unique($options[$option]);
        }
        if ($option === '--hostname') {
            // Match --hostname=value or --hostname value
            $regexForParsingHostname = '/--hostname(?:=|\s+)([^\s]+)/';
            preg_match($regexForParsingHostname, $custom_docker_run_options, $hostname_matches);
            $value = $hostname_matches[1] ?? null;
            if ($value && ! empty(trim($value))) {
                $options[$option][] = $value;
                $options[$option] = array_unique($options[$option]);
            }
        }
        if ($option === '--entrypoint') {
            $value = null;
            // Match --entrypoint=value or --entrypoint value
            // Handle quoted strings with escaped quotes: --entrypoint "python -c \"print('hi')\""
            // Pattern matches: double-quoted (with escapes), single-quoted (with escapes), or unquoted values
            if (preg_match(
                '/--entrypoint(?:=|\s+)(?<raw>"(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\'|[^\s]+)/',
                $custom_docker_run_options,
                $entrypoint_matches
            )) {
                $rawValue = $entrypoint_matches['raw'];
                // Handle double-quoted strings: strip quotes and unescape special characters
                if (str_starts_with($rawValue, '"') && str_ends_with($rawValue, '"')) {
                    $inner = substr($rawValue, 1, -1);
                    // Unescape backslash sequences: \" \$ \` \\
                    $value = preg_replace('/\\\\(["$`\\\\])/', '$1', $inner);
                } elseif (str_starts_with($rawValue, "'") && str_ends_with($rawValue, "'")) {
                    // Handle single-quoted strings: just strip quotes (no unescaping per shell rules)
                    $value = substr($rawValue, 1, -1);
                } else {
                    // Handle unquoted values
                    $value = $rawValue;
                }
            }

            if ($value && trim($value) !== '') {
                $options[$option][] = $value;
                $options[$option] = array_values(array_unique($options[$option]));
            }

            continue;
        }
        if (isset($match[2]) && $match[2] !== '') {
            $value = $match[2];
            $options[$option][] = $value;
            $options[$option] = array_unique($options[$option]);
        } else {
            $value = true;
            $options[$option] = $value;
        }
    }
    $options = collect($options);
    // Easily get mappings from https://github.com/composerize/composerize/blob/master/packages/composerize/src/mappings.js
    foreach ($options as $option => $value) {
        if (! data_get($mapping, $option)) {
            continue;
        }
        if ($option === '--ulimit') {
            $ulimits = collect([]);
            collect($value)->map(function ($ulimit) use ($ulimits) {
                $ulimit = explode('=', $ulimit);
                $type = $ulimit[0];
                $limits = explode(':', $ulimit[1]);
                if (count($limits) == 2) {
                    $soft_limit = $limits[0];
                    $hard_limit = $limits[1];
                    $ulimits->put($type, [
                        'soft' => $soft_limit,
                        'hard' => $hard_limit,
                    ]);
                } else {
                    $soft_limit = $ulimit[1];
                    $ulimits->put($type, [
                        'soft' => $soft_limit,
                    ]);
                }
            });
            $compose_options->put($mapping[$option], $ulimits);
        } elseif ($option === '--shm-size' || $option === '--hostname') {
            if (! is_null($value) && is_array($value) && count($value) > 0 && ! empty(trim($value[0]))) {
                $compose_options->put($mapping[$option], $value[0]);
            }
        } elseif ($option === '--entrypoint') {
            if (! is_null($value) && is_array($value) && count($value) > 0 && ! empty(trim($value[0]))) {
                // Docker compose accepts entrypoint as either a string or an array
                // Keep it as a string for simplicity - docker compose will handle it
                $compose_options->put($mapping[$option], $value[0]);
            }
        } elseif ($option === '--gpus') {
            $payload = [
                'driver' => 'nvidia',
                'capabilities' => ['gpu'],
            ];
            if (! is_null($value) && is_array($value) && count($value) > 0 && ! empty(trim($value[0]))) {
                if (str($value[0]) != 'all') {
                    if (str($value[0])->contains(',')) {
                        $payload['device_ids'] = str($value[0])->explode(',')->toArray();
                    } else {
                        $payload['device_ids'] = [$value[0]];
                    }
                }
            }
            $compose_options->put('deploy', [
                'resources' => [
                    'reservations' => [
                        'devices' => [$payload],
                    ],
                ],
            ]);
        } else {
            if ($list_options->contains($option)) {
                if ($compose_options->has($mapping[$option])) {
                    $compose_options->put($mapping[$option], $options->get($mapping[$option]).','.$value);
                } else {
                    $compose_options->put($mapping[$option], $value);
                }

                continue;
            } else {
                $compose_options->put($mapping[$option], $value);

                continue;
            }
        }
    }

    return $compose_options->toArray();
}

function generateCustomDockerRunOptionsForDatabases($docker_run_options, $docker_compose, $container_name, $network)
{
    $ipv4 = data_get($docker_run_options, 'ip.0');
    $ipv6 = data_get($docker_run_options, 'ip6.0');
    data_forget($docker_run_options, 'ip');
    data_forget($docker_run_options, 'ip6');
    if ($ipv4 || $ipv6) {
        data_forget($docker_compose['services'][$container_name], 'networks');
    }
    if ($ipv4) {
        $docker_compose['services'][$container_name]['networks'][$network]['ipv4_address'] = $ipv4;
    }
    if ($ipv6) {
        $docker_compose['services'][$container_name]['networks'][$network]['ipv6_address'] = $ipv6;
    }
    $docker_compose['services'][$container_name] = array_merge_recursive($docker_compose['services'][$container_name], $docker_run_options);

    return $docker_compose;
}

/**
 * Remove Coolify's custom Docker Compose fields from parsed YAML array
 *
 * Coolify extends Docker Compose with custom fields that are processed during
 * parsing and deployment but must be removed before sending to Docker.
 *
 * Custom fields:
 * - exclude_from_hc (service-level): Exclude service from health check monitoring
 * - content (volume-level): Auto-create file with specified content during init
 * - isDirectory / is_directory (volume-level): Mark bind mount as directory
 *
 * @param  array  $yamlCompose  Parsed Docker Compose array
 * @return array Cleaned Docker Compose array with custom fields removed
 */
function stripCoolifyCustomFields(array $yamlCompose): array
{
    foreach ($yamlCompose['services'] ?? [] as $serviceName => $service) {
        // Remove service-level custom fields
        unset($yamlCompose['services'][$serviceName]['exclude_from_hc']);

        // Remove volume-level custom fields (only for long syntax - arrays)
        if (isset($service['volumes'])) {
            foreach ($service['volumes'] as $volumeName => $volume) {
                // Skip if volume is string (short syntax like 'db-data:/var/lib/postgresql/data')
                if (! is_array($volume)) {
                    continue;
                }

                unset($yamlCompose['services'][$serviceName]['volumes'][$volumeName]['content']);
                unset($yamlCompose['services'][$serviceName]['volumes'][$volumeName]['isDirectory']);
                unset($yamlCompose['services'][$serviceName]['volumes'][$volumeName]['is_directory']);
            }
        }
    }

    return $yamlCompose;
}

function validateComposeFile(string $compose, int $server_id): string|Throwable
{
    $uuid = Str::random(18);
    $server = Server::ownedByCurrentTeam()->find($server_id);
    try {
        if (! $server) {
            throw new Exception('Server not found');
        }
        $yaml_compose = Yaml::parse($compose);

        // Remove Coolify's custom fields before Docker validation
        $yaml_compose = stripCoolifyCustomFields($yaml_compose);

        $base64_compose = base64_encode(Yaml::dump($yaml_compose));
        instant_remote_process([
            "echo {$base64_compose} | base64 -d | tee /tmp/{$uuid}.yml > /dev/null",
            "chmod 600 /tmp/{$uuid}.yml",
            "docker compose -f /tmp/{$uuid}.yml config --no-interpolate --no-path-resolution -q",
            "rm /tmp/{$uuid}.yml",
        ], $server);

        return 'OK';
    } catch (Throwable $e) {
        return $e->getMessage();
    } finally {
        if (filled($server)) {
            instant_remote_process([
                "rm /tmp/{$uuid}.yml",
            ], $server, throwError: false);
        }
    }
}

function getContainerLogs(Server $server, string $container_id, int $lines = 100): string
{
    if ($server->isSwarm()) {
        $output = instant_remote_process([
            "docker service logs -n {$lines} {$container_id} 2>&1",
        ], $server);
    } else {
        $output = instant_remote_process([
            "docker logs -n {$lines} {$container_id} 2>&1",
        ], $server);
    }

    $output = removeAnsiColors($output);

    return $output;
}
function escapeEnvVariables($value)
{
    $search = ['\\', "\r", "\t", "\x0", '"', "'"];
    $replace = ['\\\\', '\\r', '\\t', '\\0', '\"', "\'"];

    return str_replace($search, $replace, $value);
}
function escapeDollarSign($value)
{
    $search = ['$'];
    $replace = ['$$'];

    return str_replace($search, $replace, $value);
}

/**
 * Escape a value for use in a bash .env file that will be sourced with 'source' command
 * Wraps the value in single quotes and escapes any single quotes within the value
 *
 * @param  string|null  $value  The value to escape
 * @return string The escaped value wrapped in single quotes
 */
function escapeBashEnvValue(?string $value): string
{
    // Handle null or empty values
    if ($value === null || $value === '') {
        return "''";
    }

    // Replace single quotes with '\'' (end quote, escaped quote, start quote)
    // This is the standard way to escape single quotes in bash single-quoted strings
    $escaped = str_replace("'", "'\\''", $value);

    // Wrap in single quotes
    return "'{$escaped}'";
}

/**
 * Escape a value for bash double-quoted strings (allows $VAR expansion)
 *
 * This function wraps values in double quotes while escaping special characters,
 * but preserves valid bash variable references like $VAR and ${VAR}.
 *
 * @param  string|null  $value  The value to escape
 * @return string The escaped value wrapped in double quotes
 */
function escapeBashDoubleQuoted(?string $value): string
{
    // Handle null or empty values
    if ($value === null || $value === '') {
        return '""';
    }

    // Step 1: Escape backslashes first (must be done before other escaping)
    $escaped = str_replace('\\', '\\\\', $value);

    // Step 2: Escape double quotes
    $escaped = str_replace('"', '\\"', $escaped);

    // Step 3: Escape backticks (command substitution)
    $escaped = str_replace('`', '\\`', $escaped);

    // Step 4: Escape invalid $ patterns while preserving valid variable references
    // Valid patterns to keep:
    //   - $VAR_NAME (alphanumeric + underscore, starting with letter or _)
    //   - ${VAR_NAME} (brace expansion)
    //   - $0-$9 (positional parameters)
    // Invalid patterns to escape: $&, $#, $$, $*, $@, $!, $(, etc.

    // Match $ followed by anything that's NOT a valid variable start
    // Valid variable starts: letter, underscore, digit (for $0-$9), or open brace
    $escaped = preg_replace(
        '/\$(?![a-zA-Z_0-9{])/',
        '\\\$',
        $escaped
    );

    // Preserve pre-escaped dollars inside double quotes: turn \\$ back into \$
    // (keeps tests like "path\\to\\file" intact while restoring \$ semantics)
    $escaped = preg_replace('/\\\\(?=\$)/', '\\\\', $escaped);

    // Wrap in double quotes
    return "\"{$escaped}\"";
}

/**
 * Generate Docker build arguments from environment variables collection
 * Returns only keys (no values) since values are sourced from environment via export
 *
 * @param  Collection|array  $variables  Collection of variables with 'key', 'value', and optionally 'is_multiline'
 * @return Collection Collection of formatted --build-arg strings (keys only)
 */
/**
 * Weblines: package-manager mirror for every Dockerfile build, so pip, npm,
 * Yarn, pnpm (corepack), bun and Prisma read our Iran mirror instead of
 * registries that Sirvan often can't reach. Passed as build-time variables:
 * the job declares `ARG <name>` after each FROM and passes the value, and
 * Docker exposes build args to RUN as environment variables, so a customer's
 * own Dockerfile picks them up unchanged. A variable the app defines itself
 * wins. WEBLINES_BUILD_MIRROR overrides the base URL; "off" disables it.
 * Read with getenv(): config/ is not part of the custom image.
 *
 * @return array<string, string>
 */
function weblinesBuildMirrorEnv(): array
{
    $base = getenv('WEBLINES_BUILD_MIRROR');
    $base = is_string($base) && trim($base) !== '' ? trim($base) : 'https://mirror.weblines.ir';
    if (strtolower($base) === 'off') {
        return [];
    }
    $base = rtrim($base, '/');

    return [
        'PIP_INDEX_URL' => "{$base}/pypi/simple/",
        'UV_DEFAULT_INDEX' => "{$base}/pypi/simple/",
        'NPM_CONFIG_REGISTRY' => "{$base}/npm/",
        'YARN_REGISTRY' => "{$base}/npm/",
        'YARN_NPM_REGISTRY_SERVER' => "{$base}/npm",
        'BUN_CONFIG_REGISTRY' => "{$base}/npm/",
        'COREPACK_NPM_REGISTRY' => "{$base}/npm",
        // corepack checks package-manager signatures against npmjs keys; our mirror serves the same tarballs over TLS.
        'COREPACK_INTEGRITY_KEYS' => '0',
        'PRISMA_ENGINES_MIRROR' => "{$base}/prisma",
    ];
}

/**
 * Weblines: Debian and Ubuntu package hosts that builds reach through the
 * mirror. Their images fetch over plain http (http://deb.debian.org/debian),
 * so `--add-host deb.debian.org:<mirror ip>` sends apt-get to the mirror's
 * caching proxy on port 80 with no change to the Dockerfile. Alpine uses
 * https and can't be redirected this way. Empty when the mirror is off, when
 * WEBLINES_APT_MIRROR=off, or when the mirror's name doesn't resolve (builds
 * then go to the real hosts, as before).
 *
 * @return array<string, string> host => mirror IPv4
 */
function weblinesAptMirrorHosts(?callable $resolve = null): array
{
    $apt = getenv('WEBLINES_APT_MIRROR');
    if (is_string($apt) && strtolower(trim($apt)) === 'off') {
        return [];
    }
    $base = weblinesBuildMirrorEnv()['PIP_INDEX_URL'] ?? null;
    $host = $base ? parse_url($base, PHP_URL_HOST) : null;
    if (! is_string($host) || $host === '') {
        return [];
    }
    $ip = ($resolve ?? 'gethostbyname')($host);
    if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return [];
    }

    // apt follows the SRV record of deb.debian.org and security.debian.org
    // (_http._tcp -> debian.map.fastlydns.net) before /etc/hosts, so that name is mapped too.
    return array_fill_keys(['deb.debian.org', 'security.debian.org', 'debian.map.fastlydns.net', 'archive.ubuntu.com', 'security.ubuntu.com'], $ip);
}

/**
 * Weblines: the RUN line that sends apk to the mirror's Alpine cache. Alpine
 * images fetch over https (https://dl-cdn.alpinelinux.org/alpine/... and, from
 * 3.25, https://cdn.alpinelinux.org/...), so the --add-host trick used for
 * Debian can't reach them; the build rewrites /etc/apk/repositories instead.
 * bale-server (2026-12-18): `apk add ffmpeg` over a slow international link
 * ran past the 60-minute deploy limit; the mirror answers a cached index in
 * 0.1 s and falls back to Arvan's mirror in Iran. Null when the mirror is
 * off or WEBLINES_ALPINE_MIRROR=off.
 */
function weblinesAlpineMirrorRun(): ?string
{
    $flag = getenv('WEBLINES_ALPINE_MIRROR');
    if (is_string($flag) && strtolower(trim($flag)) === 'off') {
        return null;
    }
    $pip = weblinesBuildMirrorEnv()['PIP_INDEX_URL'] ?? null;
    if (! $pip) {
        return null;
    }
    $base = rtrim(str_replace('/pypi/simple/', '', $pip), '/');

    // Never fails the build: no repositories file, a non-root USER or no sed all leave it as it was.
    return "RUN [ ! -w /etc/apk/repositories ] || sed -i -E 's#https?://(dl-cdn\\.alpinelinux\\.org/alpine|cdn\\.alpinelinux\\.org)/#{$base}/alpine/#' /etc/apk/repositories || true";
}

/** Service, file and container name of the one-off pre-deployment container. */
const WEBLINES_PREDEPLOY_SERVICE = 'weblines-predeploy';

/**
 * Weblines: compose file of the one-off container that runs an app's
 * pre-deployment command: the app's own image, variables, network, volumes and
 * limits, without what belongs to the serving container only. Its labels go
 * first of all: with them the proxy would send visitors to this container and
 * the status sync would count it as the app. A fixed IP is still held by the
 * old container.
 */
function weblinesPreDeployCompose(string $composeYaml, string $command): string
{
    $compose = Yaml::parse($composeYaml);
    $service = array_values($compose['services'])[0];
    foreach (['container_name', 'restart', 'ports', 'expose', 'healthcheck', 'command'] as $key) {
        unset($service[$key]);
    }
    $service['networks'] = array_keys($compose['networks']);
    $service['labels'] = ['coolify.managed=true'];
    // Compose interpolates $; the command's own $VARS belong to the container's shell.
    $service['entrypoint'] = ['sh', '-c', escapeDollarSign(str_replace(["\r\n", "\r", "\n"], ' ', $command))];
    $compose['services'] = [WEBLINES_PREDEPLOY_SERVICE => $service];

    return Yaml::dump($compose, 10);
}

/**
 * Weblines: `$run` (weblinesAlpineMirrorRun) after every FROM whose image is
 * an Alpine one by name (node:22-alpine, alpine:3.21, python:3.12-alpine).
 * Stages built FROM another stage or FROM a ${VARIABLE} are left alone, and a
 * file already carrying the line is not changed again.
 */
function weblinesAddAlpineMirror(string $dockerfile, ?string $run): string
{
    if ($run === null || str_contains($dockerfile, $run)) {
        return $dockerfile;
    }
    $lines = explode("\n", $dockerfile);
    $out = [];
    foreach ($lines as $line) {
        $out[] = $line;
        if (! preg_match('/^\s*FROM\s+(?:--\S+\s+)*(\S+)/i', $line, $m)) {
            continue;
        }
        $image = $m[1];
        if (str_contains($image, '$') || ! preg_match('/(^|[\/:@_.-])alpine([0-9:@_.-]|$)/i', $image)) {
            continue;
        }
        $out[] = $run;
    }

    return implode("\n", $out);
}

/**
 * Weblines: the compose form of the build's --add-host flags, so apt-get in a
 * compose service's build also goes through the mirror. Only services with a
 * `build:` section change; a host the service already maps is left as is.
 *
 * @param  array<string, string>  $hosts  weblinesAptMirrorHosts()
 */
function weblinesAddAptMirrorToComposeBuilds(array $services, array $hosts): array
{
    if ($hosts === []) {
        return $services;
    }
    foreach ($services as $name => $service) {
        if (! is_array($service) || ! isset($service['build'])) {
            continue;
        }
        $build = is_string($service['build']) ? ['context' => $service['build']] : $service['build'];
        if (! is_array($build)) {
            continue;
        }
        // extra_hosts is a list ("host:ip" or "host=ip") or a map (host: ip).
        $extra = $build['extra_hosts'] ?? [];
        if (! is_array($extra)) {
            continue;
        }
        $isList = array_is_list($extra);
        $taken = $isList
            ? array_map(fn ($entry) => strtolower(trim(preg_split('/[:=]/', (string) $entry, 2)[0])), $extra)
            : array_map('strtolower', array_keys($extra));
        foreach ($hosts as $host => $ip) {
            if (in_array($host, $taken, true)) {
                continue;
            }
            if ($isList) {
                $extra[] = "{$host}:{$ip}";
            } else {
                $extra[$host] = $ip;
            }
        }
        $build['extra_hosts'] = $extra;
        $services[$name]['build'] = $build;
    }

    return $services;
}

function generateDockerBuildArgs($variables): Collection
{
    $variables = collect($variables);

    return $variables->map(function ($var) {
        $key = is_array($var) ? data_get($var, 'key') : $var->key;

        // Only return the key - Docker will get the value from the environment
        return "--build-arg {$key}";
    });
}

/**
 * Generate Docker environment flags from environment variables collection
 *
 * @param  Collection|array  $variables  Collection of variables with 'key', 'value', and optionally 'is_multiline'
 * @return string Space-separated environment flags
 */
function generateDockerEnvFlags($variables): string
{
    $variables = collect($variables);

    return $variables
        ->map(function ($var) {
            $key = is_array($var) ? data_get($var, 'key') : $var->key;
            $value = is_array($var) ? data_get($var, 'value') : $var->value;
            $isMultiline = is_array($var) ? data_get($var, 'is_multiline', false) : ($var->is_multiline ?? false);

            if ($isMultiline) {
                // For multiline variables, strip surrounding quotes and escape for bash
                $raw_value = trim($value, "'");
                $escaped_value = str_replace(['\\', '"', '$', '`'], ['\\\\', '\\"', '\\$', '\\`'], $raw_value);

                return "-e {$key}=\"{$escaped_value}\"";
            }

            $escaped_value = escapeshellarg($value);

            return "-e {$key}={$escaped_value}";
        })
        ->implode(' ');
}

/**
 * Resolve deployed compose file basename and location from application settings.
 *
 * @return array{basename: string, location: string}
 */
function resolveDeployedComposeFile(string $dockerComposeLocation, int $pullRequestId = 0): array
{
    $basename = ltrim($dockerComposeLocation, '/');

    if ($basename === '') {
        $basename = 'docker-compose.yaml';
    }

    if ($pullRequestId !== 0) {
        $extension = pathinfo($basename, PATHINFO_EXTENSION) ?: 'yaml';
        $filename = pathinfo($basename, PATHINFO_FILENAME) ?: 'docker-compose';
        $directory = pathinfo($basename, PATHINFO_DIRNAME);
        $previewBasename = addPreviewDeploymentSuffix($filename, $pullRequestId).'.'.$extension;
        $basename = ($directory !== '.' ? $directory.'/' : '').$previewBasename;
    }

    return [
        'basename' => $basename,
        'location' => '/'.$basename,
    ];
}

/**
 * Auto-inject -f and --env-file flags into a docker compose command if not already present
 *
 * @param  string  $command  The docker compose command to modify
 * @param  string  $composeFilePath  The path to the compose file
 * @param  string  $envFilePath  The path to the .env file
 * @return string The modified command with injected flags
 *
 * @example
 * Input:  "docker compose build"
 * Output: "docker compose -f ./docker-compose.yml --env-file .env build"
 */
function injectDockerComposeFlags(string $command, string $composeFilePath, string $envFilePath): string
{
    $dockerComposeReplacement = 'docker compose';

    // Add -f flag if not present (checks for both -f and --file with various formats)
    // Detects: -f path, -f=path, -fpath (concatenated with path chars: . / ~), --file path, --file=path
    // Note: Uses [.~/]|$ instead of \S to prevent false positives with flags like -foo, -from, -feature
    if (! preg_match('/(?:^|\s)(?:-f(?:[=\s]|[.\/~]|$)|--file(?:=|\s))/', $command)) {
        $dockerComposeReplacement .= " -f {$composeFilePath}";
    }

    // Add --env-file flag if not present (checks for --env-file with various formats)
    // Detects: --env-file path, --env-file=path with any whitespace
    if (! preg_match('/(?:^|\s)--env-file(?:=|\s)/', $command)) {
        $dockerComposeReplacement .= " --env-file {$envFilePath}";
    }

    // Replace only first occurrence to avoid modifying comments/strings/chained commands
    return preg_replace('/docker\s+compose/', $dockerComposeReplacement, $command, 1);
}

/**
 * Inject build arguments right after build-related subcommands in docker/docker compose commands.
 * This ensures build args are only applied to build operations, not to push, pull, up, etc.
 *
 * Supports:
 * - docker compose build
 * - docker buildx build
 * - docker builder build
 * - docker build (legacy)
 *
 * Examples:
 * - Input:  "docker compose -f file.yml build"
 *   Output: "docker compose -f file.yml build --build-arg X --build-arg Y"
 *
 * - Input:  "docker buildx build --platform linux/amd64"
 *   Output: "docker buildx build --build-arg X --build-arg Y --platform linux/amd64"
 *
 * - Input:  "docker builder build --tag myimage:latest"
 *   Output: "docker builder build --build-arg X --build-arg Y --tag myimage:latest"
 *
 * - Input:  "docker compose build && docker compose push"
 *   Output: "docker compose build --build-arg X --build-arg Y && docker compose push"
 *
 * - Input:  "docker compose push"
 *   Output: "docker compose push" (unchanged - no build command found)
 *
 * @param  string  $command  The docker command
 * @param  string  $buildArgsString  The build arguments to inject (e.g., "--build-arg X --build-arg Y")
 * @return string The modified command with build args injected after build subcommand
 */
function injectDockerComposeBuildArgs(string $command, string $buildArgsString): string
{
    // Early return if no build args to inject
    if (empty(trim($buildArgsString))) {
        return $command;
    }

    // Match build-related commands:
    // - ' builder build' (docker builder build)
    // - ' buildx build' (docker buildx build)
    // - ' build' (docker compose build, docker build)
    // Followed by either:
    // - whitespace (allowing service names, flags, or any valid arguments)
    // - end of string ($)
    // This regex ensures we match build subcommands, not "build" in other contexts
    // IMPORTANT: Order matters - check longer patterns first (builder build, buildx build) before ' build'
    $pattern = '/( builder build| buildx build| build)(?=\s|$)/';

    // Replace the first occurrence of build command with build command + build-args
    $modifiedCommand = preg_replace(
        $pattern,
        '$1 '.$buildArgsString,
        $command,
        1  // Only replace first occurrence
    );

    return $modifiedCommand ?? $command;
}
