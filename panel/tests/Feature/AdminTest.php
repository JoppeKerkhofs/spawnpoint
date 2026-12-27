<?php

use App\Models\ActivityLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\Setting;
use App\Models\User;
use App\Services\MemoryLimit;
use App\Services\NodeClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['name' => 'Joppe']);
    $this->server = Server::factory()->create(['slug' => 'survival', 'name' => 'Survival']);
});

function settingsForm(array $overrides = []): array
{
    return ['base_domain' => 'mc.example.com', 'bluemap_url' => 'https://maps.example.com', ...$overrides];
}

test('panel settings override the environment and an emptied one falls back to it', function () {
    config(['panel.base_domain' => 'mc.localhost', 'panel.memory_limit_mb' => 4096]);

    $this->actingAs($this->admin)
        ->put(route('panel-settings.update'), settingsForm(['memory_limit_mb' => '8192']))
        ->assertSessionHasNoErrors();

    expect(Setting::value('base_domain'))->toBe('mc.example.com')
        ->and(MemoryLimit::mb(Node::first()))->toBe(8192);

    $this->put(route('panel-settings.update'), settingsForm(['memory_limit_mb' => '']));
    expect(MemoryLimit::mb(Node::first()))->toBe(4096);

    // Turning on required two-factor is saved; this admin has none, so the next page sends them to set it up.
    $this->put(route('panel-settings.update'), settingsForm(['require_two_factor' => '1']));
    expect((bool) Setting::value('require_two_factor'))->toBeTrue();
    $this->get(route('panel-settings.edit'))->assertRedirect(route('security.edit'));
});

test('the curseforge key is stored encrypted, kept when the field is empty, and never sent to the browser', function () {
    Http::fake(['api.curseforge.com/*' => Http::response()]);
    $this->actingAs($this->admin)->put(route('panel-settings.update'), settingsForm(['curseforge_key' => '$2a$10$secret']));

    expect(DB::table('settings')->where('key', 'curseforge_key')->value('value'))->not->toContain('secret')
        ->and(Setting::value('curseforge_key'))->toBe('$2a$10$secret');

    $this->put(route('panel-settings.update'), settingsForm());
    expect(Setting::value('curseforge_key'))->toBe('$2a$10$secret');

    $response = $this->get(route('panel-settings.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('hasCurseforgeKey', true));
    expect($response->getContent())->not->toContain('secret');

    $this->put(route('panel-settings.update'), settingsForm(['remove_curseforge_key' => '1']));
    expect(Setting::value('curseforge_key'))->toBeEmpty();
});

test('a key curseforge refuses is not saved, and one it cannot be asked about is', function () {
    Http::fake(['api.curseforge.com/*' => Http::sequence()->pushStatus(403)->pushStatus(500)]);
    $this->actingAs($this->admin);

    $this->put(route('panel-settings.update'), settingsForm(['curseforge_key' => 'fd6dbc19-not-a-key']))->assertSessionHasErrors('curseforge_key');
    expect(Setting::value('curseforge_key'))->toBeEmpty();
    Http::assertSent(fn ($request) => $request->header('x-api-key') === ['fd6dbc19-not-a-key']);

    // CurseForge being down is no reason to refuse a key.
    $this->put(route('panel-settings.update'), settingsForm(['curseforge_key' => '$2a$10$secret']))->assertSessionHasNoErrors();
    expect(Setting::value('curseforge_key'))->toBe('$2a$10$secret');
});

test('panel settings reject a bad domain and are closed to viewers', function () {
    $this->actingAs($this->admin)
        ->put(route('panel-settings.update'), settingsForm(['base_domain' => 'not a domain/..']))
        ->assertSessionHasErrors('base_domain');

    $this->actingAs(User::factory()->create());
    $this->get(route('panel-settings.edit'))->assertForbidden();
    $this->put(route('panel-settings.update'), settingsForm())->assertForbidden();
    $this->get(route('activity.index'))->assertForbidden();
});

test('when two-factor is required, users without it are sent to set it up', function () {
    Setting::put('require_two_factor', '1');

    $this->actingAs($this->admin)->get(route('dashboard'))->assertRedirect(route('security.edit'));
    $this->get(route('profile.edit'))->assertOk();

    $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->get(route('dashboard'))->assertOk();
});

test('a section of the settings is saved on its own', function () {
    $this->actingAs($this->admin)->put(route('panel-settings.update'), settingsForm(['memory_limit_mb' => '8192', 'privacy_contact' => 'Joppe']));

    // Only the section's fields are read: nothing else is required, changed or cleared.
    $this->put(route('panel-settings.update'), ['section' => 'data', 'activity_retention_days' => '30', 'base_domain' => 'other.example'])
        ->assertSessionHasNoErrors();

    expect(Setting::value('activity_retention_days'))->toBe('30')
        ->and(Setting::value('memory_limit_mb'))->toBe('8192')
        ->and(Setting::value('privacy_contact'))->toBe('Joppe')
        ->and(Setting::value('base_domain'))->not->toBe('other.example');

    $this->put(route('panel-settings.update'), ['section' => 'general', 'base_domain' => ''])->assertSessionHasErrors('base_domain');
    $this->put(route('panel-settings.update'), ['section' => 'nonsense'])->assertSessionHasErrors('section');
});

test('actions leave a trail with who, what and which server', function () {
    Http::fake(['node.test:8080/*' => Http::response(status: 202)]);
    $this->actingAs($this->admin);

    $this->post(route('servers.power', [$this->server, 'stop']));
    $this->post(route('servers.backups.restore', [$this->server, '1794600000.tar.gz']));
    $this->put(route('servers.files.save', $this->server), ['path' => 'ops.json', 'content' => '[]']);

    expect(ActivityLog::query()->orderBy('id')->get()->map->only('actor', 'event', 'subject', 'properties')->all())->toBe([
        ['actor' => 'Joppe', 'event' => 'server.stop', 'subject' => 'survival', 'properties' => null],
        ['actor' => 'Joppe', 'event' => 'backup.restore', 'subject' => 'survival', 'properties' => ['backup' => '1794600000.tar.gz']],
        ['actor' => 'Joppe', 'event' => 'file.save', 'subject' => 'survival', 'properties' => ['path' => 'ops.json']],
    ]);

    $this->get(route('activity.index', ['server' => 'survival']))
        ->assertInertia(fn (Assert $page) => $page->has('entries', 3)->where('entries.0.event', 'file.save'));
    $this->get(route('activity.index', ['server' => 'other']))
        ->assertInertia(fn (Assert $page) => $page->has('entries', 0));
});

test('nothing is recorded when the node refuses', function () {
    Http::fake(['node.test:8080/*' => Http::response(status: 409)]);

    $this->actingAs($this->admin)->post(route('servers.power', [$this->server, 'stop']));

    expect(ActivityLog::count())->toBe(0);
});

test('an action through the api names the token that did it', function () {
    Http::fake(['node.test:8080/*' => Http::response(status: 202)]);
    $token = $this->admin->createToken('Phone', ['servers:power'])->plainTextToken;

    $this->postJson('/api/v1/servers/survival/power/start', [], ['Authorization' => "Bearer {$token}"])->assertStatus(202);

    expect(ActivityLog::sole()->only('actor', 'event'))->toBe(['actor' => 'Joppe (API token: Phone)', 'event' => 'server.start']);
});

test('ops, whitelist, jvm flags and cpu limit are parsed, stored and sent to the node', function () {
    Http::fake(['node.test:8080/*' => Http::response(status: 202)]);

    $this->actingAs($this->admin)->put(route('servers.update', $this->server), [
        'name' => 'Survival', 'server_type' => 'PAPER', 'mc_version' => 'LATEST', 'java_version' => '25', 'memory_mb' => '4096',
        'motd' => 'Hi', 'difficulty' => 'normal', 'mode' => 'survival', 'max_players' => '20',
        'ops' => "JoppeK, Lien_B\nJoppeK", 'whitelist' => '1', 'whitelist_names' => 'MaartenVH', 'jvm_opts' => '-XX:+UseZGC', 'cpu_limit' => '2.5',
        'auto_restart' => '1', 'offline_mode' => '1', 'client_jvm_opts' => '-XX:+UseG1GC',
    ])->assertSessionHasNoErrors();

    expect($this->server->refresh()->settings['client_jvm_opts'])->toBe('-XX:+UseG1GC');
    Http::assertSent(fn (Request $request) => $request['ops'] === ['JoppeK', 'Lien_B']
        && $request['whitelist'] === ['MaartenVH']
        && $request['whitelist_on'] === true
        && $request['jvm_opts'] === '-XX:+UseZGC'
        && $request['cpu_limit'] === 2.5
        && $request['auto_restart'] === true
        && $request['offline_mode'] === true);
});

test('player names and cpu limits are validated', function (array $overrides, string $field) {
    Http::fake();

    $this->actingAs($this->admin)->put(route('servers.update', $this->server), [
        'name' => 'Survival', 'server_type' => 'PAPER', 'mc_version' => 'LATEST', 'java_version' => '25', 'memory_mb' => '4096',
        'motd' => 'Hi', 'difficulty' => 'normal', 'mode' => 'survival', 'max_players' => '20', ...$overrides,
    ])->assertSessionHasErrors($field);

    Http::assertNothingSent();
})->with([
    'op with a bad character' => [['ops' => 'Steve; rm -rf'], 'ops'],
    'whitelist name too long' => [['whitelist_names' => 'ANameThatIsFarTooLong'], 'whitelist_names'],
    'cpu limit too small' => [['cpu_limit' => '0.01'], 'cpu_limit'],
    'jvm flags with a line break' => [['jvm_opts' => "-Xmx1G\n-evil"], 'jvm_opts'],
    'player jvm flags with a line break' => [['client_jvm_opts' => "-Dx\n-evil"], 'client_jvm_opts'],
]);

test('a server saved before these options existed still sends valid defaults', function () {
    Http::fake(['node.test:8080/*' => Http::response(status: 202)]);
    $this->server->update(['settings' => ['motd' => 'Old', 'difficulty' => 'normal', 'mode' => 'survival', 'max_players' => 20]]);
    Sanctum::actingAs($this->admin, ['servers:power']);

    (new NodeClient($this->server->node))->apply($this->server->refresh());

    Http::assertSent(fn (Request $request) => $request['ops'] === [] && $request['whitelist_on'] === false && $request['cpu_limit'] === null);
});

test('the api documentation covers every api route', function () {
    $documented = [];
    foreach (json_decode(file_get_contents(resource_path('api/openapi.json')), true)['paths'] as $path => $methods) {
        foreach (array_keys($methods) as $method) {
            $documented[] = strtoupper($method).' api/v1'.$path;
        }
    }

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/'))
        ->map(fn ($route) => $route->methods()[0].' '.$route->uri())
        ->sort()->values()->all();
    sort($documented);

    expect($documented)->toBe($routes);

    $this->actingAs(User::factory()->create())->get(route('api-docs'))->assertOk();
    $this->get(route('api-docs.spec'))->assertOk()->assertJsonPath('openapi', '3.1.0');
});

test('the production compose files run the version in composer.json', function () {
    $version = config('app.version');

    foreach (['compose.prod.yaml' => 2, 'compose.node.yaml' => 1] as $file => $images) {
        expect(substr_count((string) file_get_contents(base_path("../{$file}")), "\${PANEL_VERSION:-{$version}}"))->toBe($images, $file);
    }
});

test('the privacy policy is public and names who runs the installation', function () {
    $this->get(route('privacy'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Privacy')
        ->where('operator', null)
        ->where('addsDnsRecords', false));

    $settings = [
        'base_domain' => 'mc.example.com', 'bluemap_url' => 'http://localhost:8100',
        'privacy_contact' => 'Jane Doe, jane@example.com',
    ];
    $this->actingAs(User::factory()->create())->put(route('panel-settings.update'), $settings)->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->put(route('panel-settings.update'), $settings)->assertSessionHasNoErrors();

    auth()->logout();
    $this->get(route('privacy'))->assertInertia(fn (Assert $page) => $page->where('operator', 'Jane Doe, jane@example.com'));
});

test('the privacy policy of the app is public', function () {
    // The App Store and the app link to this exact address.
    $this->get('/app-privacy')->assertOk()->assertInertia(fn (Assert $page) => $page->component('AppPrivacy'));
});

test('the support page is public and names who to contact', function () {
    config(['mail.default' => 'log']);
    $this->get(route('support'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Support')
        ->where('operator', null)
        ->where('canResetPassword', false));

    $this->actingAs(User::factory()->admin()->create())->put(route('panel-settings.update'), [
        'base_domain' => 'mc.example.com', 'bluemap_url' => 'http://localhost:8100',
        'privacy_contact' => 'Jane Doe, jane@example.com',
    ])->assertSessionHasNoErrors();
    config(['mail.default' => 'smtp']);

    auth()->logout();
    $this->get(route('support'))->assertInertia(fn (Assert $page) => $page
        ->where('operator', 'Jane Doe, jane@example.com')
        ->where('baseDomain', 'mc.example.com')
        ->where('canResetPassword', true));
});

test('the activity log is pruned to the retention, and keeps everything at zero', function () {
    $entry = function (int $daysAgo): void {
        ActivityLog::create(['actor' => 'System', 'event' => 'server.start', 'created_at' => now()->subDays($daysAgo)]);
    };
    $entry(100);
    $entry(10);

    Setting::put('activity_retention_days', '30');
    $this->artisan('activity:prune')->assertSuccessful();
    expect(ActivityLog::count())->toBe(1);

    Setting::put('activity_retention_days', '0');
    $this->artisan('activity:prune')->assertSuccessful();
    expect(ActivityLog::count())->toBe(1);
});
