<?php

use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function packForm(array $overrides = []): array
{
    return [
        'name' => 'Cobblemon',
        'slug' => 'cobblemon',
        'server_type' => 'MODRINTH',
        'mc_version' => 'LATEST',
        'java_version' => '21',
        'memory_mb' => '6144',
        'motd' => 'Hello',
        'difficulty' => 'normal',
        'mode' => 'survival',
        'max_players' => '20',
        'eula' => '1',
        'modpack_project' => 'cobblemon-fabric',
        'modpack_name' => 'Cobblemon Official',
        'modpack_icon' => 'https://cdn.modrinth.com/data/x/icon.png',
        ...$overrides,
    ];
}

test('modrinth search returns packs in the shape the picker shows', function () {
    Http::fake(['api.modrinth.com/*' => Http::response(['hits' => [
        ['slug' => 'cobblemon-fabric', 'title' => 'Cobblemon Official', 'description' => 'Pokemon', 'icon_url' => '', 'downloads' => 5000],
    ]])]);

    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('modpacks.search', ['platform' => 'MODRINTH', 'q' => 'cobble']))
        ->assertExactJson(['packs' => [
            ['project' => 'cobblemon-fabric', 'name' => 'Cobblemon Official', 'description' => 'Pokemon', 'icon' => null, 'downloads' => 5000],
        ]]);

    Http::assertSent(fn (Request $request) => $request['query'] === 'cobble' && str_contains($request['facets'], 'project_type:modpack'));
});

test('a search can be sorted and continued where the last page ended', function () {
    config(['panel.curseforge_key' => 'secret-key']);
    Http::fake(['api.modrinth.com/*' => Http::response(['hits' => []]), 'api.curseforge.com/*' => Http::response(['data' => []])]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('modpacks.search', ['platform' => 'MODRINTH', 'sort' => 'newest', 'offset' => 20]))->assertOk();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'modrinth') && $request['index'] === 'newest' && (int) $request['offset'] === 20 && (int) $request['limit'] === 20);

    $this->getJson(route('modpacks.search', ['platform' => 'AUTO_CURSEFORGE', 'sort' => 'updated', 'offset' => 40]))->assertOk();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'curseforge') && (int) $request['sortField'] === 3 && (int) $request['index'] === 40 && (int) $request['pageSize'] === 20);

    // FTB's list has no pages: past the first there is nothing.
    $this->getJson(route('modpacks.search', ['platform' => 'FTBA', 'offset' => 20]))->assertExactJson(['packs' => []]);

    $this->getJson(route('modpacks.search', ['platform' => 'MODRINTH', 'sort' => 'author']))->assertStatus(422);
    $this->getJson(route('modpacks.search', ['platform' => 'MODRINTH', 'offset' => -1]))->assertStatus(422);
});

test('a pack given as a link gets its name and picture from modrinth', function () {
    Node::factory()->create();
    Http::fake([
        'api.modrinth.com/v2/project/cobblemon-fabric' => Http::response(['title' => 'Cobblemon Official', 'icon_url' => 'https://cdn.modrinth.com/data/x/icon.png']),
        'api.modrinth.com/*' => Http::response(status: 500),
        '*' => Http::response(status: 202),
    ]);
    $this->actingAs(User::factory()->admin()->create());
    $link = 'https://modrinth.com/modpack/cobblemon-fabric/version/1.6';

    $this->post(route('servers.store'), packForm(['modpack_project' => $link, 'modpack_name' => $link, 'modpack_icon' => '']));
    expect(Server::firstWhere('slug', 'cobblemon')->modpack)->toMatchArray(['project' => $link, 'name' => 'Cobblemon Official', 'icon' => 'https://cdn.modrinth.com/data/x/icon.png']);

    // Modrinth not answering never stops the server from being made.
    $other = 'https://modrinth.com/modpack/unknown';
    $this->post(route('servers.store'), packForm(['slug' => 'other', 'modpack_project' => $other, 'modpack_name' => $other, 'modpack_icon' => '']));
    expect(Server::firstWhere('slug', 'other')->modpack)->toMatchArray(['name' => $other, 'icon' => null]);
});

test('a curseforge pack offers its versions, and a chosen one reaches the node', function () {
    config(['panel.curseforge_key' => 'secret-key']);
    Node::factory()->create();
    Http::fake([
        'api.curseforge.com/v1/mods/search*' => Http::response(['data' => [['id' => 925200]]]),
        'api.curseforge.com/v1/mods/925200/files*' => Http::response(['data' => [
            ['id' => 7001, 'displayName' => 'ATM10 4.1', 'fileDate' => '2026-01-01T00:00:00Z'],
            ['id' => 7002, 'displayName' => 'ATM10 4.2', 'fileDate' => '2026-02-01T00:00:00Z'],
        ]]),
        '*' => Http::response(status: 202),
    ]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('modpacks.versions', ['platform' => 'AUTO_CURSEFORGE', 'project' => 'all-the-mods-10']))
        ->assertExactJson(['versions' => [['id' => '7002', 'name' => 'ATM10 4.2'], ['id' => '7001', 'name' => 'ATM10 4.1']]]);

    $form = ['server_type' => 'AUTO_CURSEFORGE', 'modpack_project' => 'all-the-mods-10', 'modpack_version' => '7001', 'modpack_version_name' => 'ATM10 4.1'];
    $this->post(route('servers.store'), packForm($form));
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['modpack'] === 'all-the-mods-10' && $request['modpack_version'] === '7001');

    $this->post(route('servers.store'), packForm([...$form, 'slug' => 'other', 'modpack_version' => 'abc']))->assertSessionHasErrors('modpack_version');
});

test('a pasted link is looked up for the picker', function () {
    Http::fake([
        'api.modrinth.com/v2/project/cobblemon-fabric' => Http::response(['title' => 'Cobblemon Official', 'icon_url' => 'https://cdn.modrinth.com/data/x/icon.png']),
        '*' => Http::response(status: 404),
    ]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('modpacks.lookup', ['link' => 'https://modrinth.com/modpack/cobblemon-fabric/version/1.6']))
        ->assertExactJson(['name' => 'Cobblemon Official', 'icon' => 'https://cdn.modrinth.com/data/x/icon.png']);
    $this->getJson(route('modpacks.lookup', ['link' => 'https://modrinth.com/modpack/unknown']))->assertNotFound();
    $this->getJson(route('modpacks.lookup', ['link' => 'https://evil.example/modpack/x']))->assertStatus(422);
});

test('curseforge search sends the key and never returns it', function () {
    config(['panel.curseforge_key' => 'secret-key']);
    Http::fake(['api.curseforge.com/*' => Http::response(['data' => [
        ['slug' => 'all-the-mods-10', 'name' => 'All the Mods 10', 'summary' => 'Kitchen sink', 'logo' => ['thumbnailUrl' => 'https://media.forgecdn.net/a.png'], 'downloadCount' => 9],
    ]])]);

    $response = $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('modpacks.search', ['platform' => 'AUTO_CURSEFORGE', 'q' => 'atm']))
        ->assertJsonPath('packs.0.project', 'all-the-mods-10');

    expect($response->getContent())->not->toContain('secret-key');
    Http::assertSent(fn (Request $request) => $request->header('x-api-key') === ['secret-key']);
});

test('a key curseforge refuses is named in the picker', function () {
    config(['panel.curseforge_key' => 'wrong-key']);
    Http::fake(['api.curseforge.com/*' => Http::response(status: 403)]);

    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('modpacks.search', ['platform' => 'AUTO_CURSEFORGE']))
        ->assertStatus(502)->assertJsonPath('message', 'CurseForge refused the API key saved in the panel settings.');
});

test('curseforge cannot be searched or installed without a key', function () {
    Node::factory()->create();
    Http::fake();
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('modpacks.search', ['platform' => 'AUTO_CURSEFORGE']))->assertStatus(422);
    $this->post(route('servers.store'), packForm(['server_type' => 'AUTO_CURSEFORGE', 'modpack_project' => 'all-the-mods-10']))
        ->assertSessionHasErrors('modpack_project');

    Http::assertNothingSent();
});

test('ftb search looks up each hit, and a pack is installed by its number and chosen version', function () {
    Node::factory()->create();
    Http::fake([
        'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::response(['packs' => [100]]),
        'api.feed-the-beast.com/v1/modpacks/public/modpack/100' => Http::response([
            'status' => 'success', 'id' => 100, 'name' => 'FTB StoneBlock 3', 'synopsis' => 'Stone', 'installs' => 7,
            'art' => [['type' => 'splash', 'url' => 'https://cdn.example/s.png'], ['type' => 'square', 'url' => 'https://cdn.example/q.png']],
            'versions' => [['id' => 1, 'name' => '1.0.0', 'type' => 'release'], ['id' => 2, 'name' => '1.1.0', 'type' => 'beta']],
        ]),
        'node.test:8080/servers/cobblemon' => Http::response(status: 202),
    ]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('modpacks.search', ['platform' => 'FTBA', 'q' => 'stoneblock']))
        ->assertExactJson(['packs' => [['project' => '100', 'name' => 'FTB StoneBlock 3', 'description' => 'Stone', 'icon' => 'https://cdn.example/q.png', 'downloads' => 7]]]);
    $this->getJson(route('modpacks.versions', ['platform' => 'FTBA', 'project' => '100']))
        ->assertExactJson(['versions' => [['id' => '2', 'name' => '1.1.0 (beta)'], ['id' => '1', 'name' => '1.0.0 (release)']]]);
    $this->getJson(route('modpacks.versions', ['platform' => 'FTBA', 'project' => '../../secret']))->assertStatus(422);

    $this->post(route('servers.store'), packForm(['server_type' => 'FTBA', 'modpack_project' => 'stoneblock']))->assertSessionHasErrors('modpack_project');
    $this->post(route('servers.store'), packForm(['server_type' => 'FTBA', 'modpack_project' => '100', 'modpack_version' => '2']))->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['server_type'] === 'FTBA' && $request['modpack'] === '100' && $request['modpack_version'] === '2');
});

test('a chosen modrinth version is sent as a link to that version', function () {
    Node::factory()->create();
    Http::fake(['node.test:8080/servers/cobblemon' => Http::response(status: 202), '*' => Http::response()]);

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.store'), packForm(['modpack_version' => 'OWMBuM7X', 'modpack_version_name' => '26.5.1']))
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['modpack'] === 'https://modrinth.com/modpack/cobblemon-fabric/version/OWMBuM7X' && $request['modpack_version'] === null);
});

test('viewers cannot search modpacks', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('modpacks.search', ['platform' => 'MODRINTH']))
        ->assertForbidden();
});

test('a modrinth pack is stored and passed to the node', function () {
    Node::factory()->create();
    Http::fake(['node.test:8080/servers/cobblemon' => Http::response(status: 202), '*' => Http::response()]);

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.store'), packForm())
        ->assertRedirect(route('servers.show', 'cobblemon'));

    expect(Server::sole()->modpack)->toBe(['project' => 'cobblemon-fabric', 'name' => 'Cobblemon Official', 'icon' => 'https://cdn.modrinth.com/data/x/icon.png', 'version' => null, 'version_name' => null]);
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['server_type'] === 'MODRINTH'
        && $request['modpack'] === 'cobblemon-fabric'
        && $request['cf_api_key'] === null);
});

test('a curseforge pack sends the key to the node only', function () {
    config(['panel.curseforge_key' => 'secret-key']);
    Node::factory()->create();
    Http::fake(['node.test:8080/servers/cobblemon' => Http::response(status: 202), '*' => Http::response()]);

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.store'), packForm(['server_type' => 'AUTO_CURSEFORGE', 'modpack_project' => 'all-the-mods-10']));

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['modpack'] === 'all-the-mods-10' && $request['cf_api_key'] === 'secret-key');
});

test('a pack must be a slug or a modrinth link', function (array $overrides) {
    Node::factory()->create();
    Http::fake();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.store'), packForm($overrides))
        ->assertSessionHasErrors('modpack_project');

    Http::assertNothingSent();
})->with([
    'missing' => [['modpack_project' => '']],
    'another site' => [['modpack_project' => 'https://evil.example/pack.mrpack']],
    'extra text' => [['modpack_project' => 'pack -e X=1']],
]);

test('a plain loader server drops any pack fields', function () {
    Node::factory()->create();
    Http::fake(['node.test:8080/servers/cobblemon' => Http::response(status: 202), '*' => Http::response()]);

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.store'), packForm(['server_type' => 'FABRIC']));

    expect(Server::sole()->modpack)->toBeNull();
    Http::assertSent(fn (Request $request) => $request['server_type'] === 'FABRIC' && $request['modpack'] === null);
});
