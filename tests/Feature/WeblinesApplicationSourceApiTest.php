<?php

/*
 * Weblines: PATCH /applications/{uuid} with github_app_uuid moves an existing
 * app to another repository or another way of reading it.
 */

use App\Models\Application;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

function weblinesGithubApp(Team $team, array $extra = []): GithubApp
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    $key = PrivateKey::create(['name' => 'Key '.$team->id, 'private_key' => $pem, 'team_id' => $team->id]);

    return GithubApp::create([
        'name' => 'App '.$team->id,
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'custom_user' => 'git',
        'custom_port' => 22,
        'app_id' => 1,
        'installation_id' => 67890,
        'client_id' => 'c',
        'client_secret' => 's',
        'webhook_secret' => 'w',
        'private_key_id' => $key->id,
        'team_id' => $team->id,
        'is_system_wide' => false,
        ...$extra,
    ]);
}

beforeEach(function () {
    config(['app.maintenance.driver' => 'file']); // no Redis in tests
    // The API middleware reads this row (404 without it).
    if (! InstanceSettings::find(0)) {
        (new InstanceSettings)->forceFill(['id' => 0, 'is_api_enabled' => true])->save();
    }
    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);
    $this->bearer = $this->user->createToken('t', ['*'])->plainTextToken;

    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => $server->standaloneDockers()->firstOrCreate(
        ['network' => 'coolify'],
        ['uuid' => (string) new Cuid2, 'name' => 'd']
    ));
    $project = Project::create(['uuid' => (string) new Cuid2, 'name' => 'p', 'team_id' => $this->team->id]);

    if (! GithubApp::find(0)) {
        $public = new GithubApp;
        $public->forceFill([
            'id' => 0, 'uuid' => (string) new Cuid2, 'name' => 'Public GitHub', 'api_url' => 'https://api.github.com',
            'html_url' => 'https://github.com', 'is_public' => true, 'team_id' => $this->team->id,
        ])->save();
    }
    $this->githubApp = weblinesGithubApp($this->team);

    $this->app_ = Application::factory()->create([
        'environment_id' => $project->environments()->first()->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'git_repository' => 'acme/old',
        'git_branch' => 'main',
    ]);
    $this->app_->forceFill(['source_id' => 0, 'source_type' => GithubApp::class])->save();

    $this->fakeGithub = fn (int $status = 200) => Http::fake([
        'https://api.github.com/zen' => fn () => Http::response('z', 200, ['Date' => now()->toRfc7231String()]),
        'https://api.github.com/app/installations/67890/access_tokens' => Http::response(['token' => 'tok'], 201),
        'https://api.github.com/repos/*' => Http::response($status === 200 ? ['id' => 4242] : ['message' => 'x'], $status),
    ]);
    $this->send = fn (array $body) => $this->withHeaders(['Authorization' => 'Bearer '.$this->bearer])
        ->patchJson("/api/v1/applications/{$this->app_->uuid}", $body);
});

test('moves a public app to the GitHub App and keeps the rest', function () {
    ($this->fakeGithub)();
    ($this->send)(['github_app_uuid' => $this->githubApp->uuid, 'git_repository' => 'https://github.com/acme/new.git', 'git_branch' => 'prod'])
        ->assertOk();
    $app = $this->app_->fresh();
    expect($app->source_id)->toBe($this->githubApp->id)
        ->and($app->source_type)->toBe(GithubApp::class)
        ->and($app->git_repository)->toBe('acme/new')
        ->and($app->git_branch)->toBe('prod')
        ->and($app->repository_project_id)->toBe(4242)
        ->and($app->build_pack)->toBe($this->app_->build_pack);
});

test('drops a deploy key, which would win over the source', function () {
    ($this->fakeGithub)();
    $this->app_->forceFill(['private_key_id' => $this->githubApp->private_key_id])->save();
    ($this->send)(['github_app_uuid' => $this->githubApp->uuid, 'git_repository' => 'acme/new'])->assertOk();
    expect($this->app_->fresh()->private_key_id)->toBeNull()
        ->and($this->app_->fresh()->deploymentType())->toBe('source');
});

test('moves an app back to the public source without calling GitHub', function () {
    Http::fake();
    $this->app_->forceFill(['source_id' => $this->githubApp->id, 'repository_project_id' => 7])->save();
    ($this->send)(['github_app_uuid' => 'public', 'git_repository' => 'https://github.com/acme/open'])->assertOk();
    $app = $this->app_->fresh();
    expect($app->source_id)->toBe(0)->and($app->git_repository)->toBe('acme/open')->and($app->repository_project_id)->toBeNull();
    Http::assertNothingSent();
});

test('changes nothing when the GitHub App cannot read the repository', function (int $status, int $answer) {
    ($this->fakeGithub)($status);
    ($this->send)(['github_app_uuid' => $this->githubApp->uuid, 'git_repository' => 'acme/hidden', 'git_branch' => 'x', 'is_auto_deploy_enabled' => false])
        ->assertStatus($answer);
    $app = $this->app_->fresh();
    expect($app->source_id)->toBe(0)->and($app->git_repository)->toBe('acme/old')->and($app->git_branch)->toBe('main');
})->with([[404, 404], [403, 404], [500, 400]]);

test('refuses a GitHub App of another team', function () {
    ($this->fakeGithub)();
    $other = weblinesGithubApp(Team::factory()->create());
    ($this->send)(['github_app_uuid' => $other->uuid, 'git_repository' => 'acme/new'])->assertNotFound();
    expect($this->app_->fresh()->source_id)->toBe(0);
});

test('needs an owner/repo on GitHub', function (array $body) {
    ($this->send)(['github_app_uuid' => $this->githubApp->uuid, ...$body])->assertStatus(422);
    expect($this->app_->fresh()->git_repository)->toBe('acme/old');
})->with([[[]], [['git_repository' => 'https://gitlab.com/acme/new']], [['git_repository' => 'acme']], [['git_repository' => 'acme/new;id']]]);

test('leaves the source alone when github_app_uuid is not sent', function () {
    ($this->send)(['git_branch' => 'dev'])->assertOk();
    expect($this->app_->fresh()->source_id)->toBe(0)->and($this->app_->fresh()->git_branch)->toBe('dev');
});
