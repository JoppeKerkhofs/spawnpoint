<?php

namespace App\Services;

use App\Exceptions\ModrinthUnavailable;
use App\Models\Server;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Mods from Modrinth for one server. Nothing is recorded: the server's mods folder is the truth.
 */
class Mods
{
    private const string MODRINTH = 'https://api.modrinth.com/v2';

    // CurseForge's numbers for the loaders.
    private const array CURSEFORGE_LOADERS = [1 => 'forge', 4 => 'fabric', 5 => 'quilt', 6 => 'neoforge'];

    /**
     * The loader and Minecraft version a server's mods must be built for, or null when that
     * cannot be found out right now.
     *
     * @return array{loader: string, version: string}|null
     */
    public static function target(Server $server): ?array
    {
        if (in_array($server->server_type, Server::MOD_LOADERS, true)) {
            $version = $server->mc_version === 'LATEST' ? (MinecraftVersions::releases()[0] ?? null) : $server->mc_version;

            return $version === null ? null : ['loader' => strtolower($server->server_type), 'version' => $version];
        }

        $key = "mod-target:{$server->id}:".md5((string) json_encode($server->modpack));

        if (($target = Cache::get($key)) === null) {
            try {
                $target = self::packTarget($server);
            } catch (ConnectionException|RequestException|ModrinthUnavailable) {
                return null;
            }

            if ($target !== null) {
                Cache::put($key, $target, now()->addDay());
            }
        }

        return $target;
    }

    /**
     * What a server really runs, read from the records the Minecraft image leaves in its folder
     * when it installs a pack or a loader. Every part is null while that is not known.
     *
     * @return array{version: string|null, version_name: string|null, loader: string|null, loader_version: string|null, game: string|null, files: list<string>|null}
     */
    public static function runs(Server $server): array
    {
        // ponytail: a minute old at most; have the node report it with the states if that is too slow.
        return Cache::remember("runs:{$server->id}", 60, function () use ($server): array {
            $read = fn (string $file): array => (array) rescue(fn () => (new NodeClient($server->node))->download($server, $file)->json(), [], report: false);
            $target = self::target($server);
            $pack = match ($server->server_type) {
                'MODRINTH' => $read('.modrinth-modpack-manifest.json'),
                'AUTO_CURSEFORGE' => $read('.curseforge-manifest.json'),
                'FTBA' => $read('.manifest.json'),
                default => [],
            };
            $loader = $pack['modPackTargets']['modLoader']['name'] ?? $target['loader'] ?? null;
            // FTB brings its own loader; everywhere else the image installs one and records it.
            $installed = $loader === null || isset($pack['modPackTargets']) ? [] : $read(".{$loader}-manifest.json");
            $version = $pack['versionId'] ?? $pack['fileId'] ?? null;
            $chosen = $server->modpack['version'] ?? null;

            return [
                'version' => $version === null ? null : (string) $version,
                'version_name' => $pack['versionName'] ?? $pack['modpackVersion'] ?? ($version !== null && $version === $chosen ? ($server->modpack['version_name'] ?? null) : null),
                'loader' => $loader,
                'loader_version' => $pack['modPackTargets']['modLoader']['version'] ?? $installed['origin']['loader'] ?? $installed['forgeVersion'] ?? null,
                'game' => $pack['modPackTargets']['mcVersion'] ?? $pack['dependencies']['minecraft'] ?? $installed['origin']['game'] ?? $installed['minecraftVersion'] ?? $target['version'] ?? null,
                'files' => isset($pack['files']) ? array_values(array_filter(array_map(self::packFile(...), (array) $pack['files']))) : null,
            ];
        });
    }

    /**
     * One file of a pack as a path in the server's folder; each catalogue's record writes it its own way.
     */
    private static function packFile(mixed $file): ?string
    {
        return match (true) {
            is_string($file) => $file,
            isset($file['path'], $file['name']) => ltrim("{$file['path']}/{$file['name']}", './'),
            isset($file['path']) => (string) $file['path'],
            default => null,
        };
    }

    /**
     * What a player's game needs in its mods folder to join. For a pack server only what was
     * changed on top of the pack, which the player's launcher installs itself: the jars added,
     * and the pack's jars that were taken out. Mods that do not run in the game are left out.
     *
     * @param  list<string>|null  $pack  The pack's own files, or null for a server without a pack.
     * @param  list<array{name: string, size: int, sha512: string}>  $players  The jars for players only.
     * @return array{mods: list<array{file: string, sha512: string, size: int, url: string|null}>, removed: list<string>}
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws ModrinthUnavailable
     */
    public static function client(Server $server, ?array $pack, array $players = []): array
    {
        $jars = [...(new NodeClient($server->node))->mods($server), ...$players];
        $packed = array_map(basename(...), array_filter($pack ?? [], fn (string $file): bool => (bool) preg_match('#^mods/[^/]+\.jar$#', $file)));
        $added = array_values(array_filter($jars, fn (array $jar): bool => ! in_array($jar['name'], $packed, true)));
        $known = $added === [] ? [] : self::modrinth('post', '/version_files', ['hashes' => array_column($added, 'sha512'), 'algorithm' => 'sha512']);
        $projects = $known === [] ? [] : self::projects(array_column($known, 'project_id'));
        $mods = [];

        foreach ($added as $jar) {
            $version = $known[$jar['sha512']] ?? null;

            if (($projects[$version['project_id'] ?? '']['client_side'] ?? null) === 'unsupported') {
                continue;
            }

            $file = Arr::first($version['files'] ?? [], fn (array $file): bool => ($file['hashes']['sha512'] ?? null) === $jar['sha512']);
            $mods[] = ['file' => $jar['name'], 'sha512' => $jar['sha512'], 'size' => $jar['size'], 'url' => $file['url'] ?? null];
        }

        return ['mods' => $mods, 'removed' => array_values(array_diff($packed, array_column($jars, 'name')))];
    }

    /**
     * Search Modrinth for mods that have a build for the target and run on a server, or for
     * players only: the ones that run in the game and not on a server.
     *
     * @param  array{loader: string, version: string}  $target
     * @return array{mods: list<array{project: string, name: string, description: string, icon: string|null, downloads: int}>, more: bool}
     *
     * @throws ModrinthUnavailable
     */
    public static function search(array $target, string $query, int $offset, bool $players = false): array
    {
        $found = self::modrinth('get', '/search', [
            'query' => $query,
            'facets' => json_encode([['project_type:mod'], ["categories:{$target['loader']}"], ["versions:{$target['version']}"], ...($players ? [['client_side:required', 'client_side:optional'], ['server_side:unsupported']] : [['server_side:required', 'server_side:optional']])]),
            'index' => $query === '' ? 'downloads' : 'relevance',
            'offset' => $offset,
            'limit' => 20,
        ]);

        $mods = [];
        foreach ($found['hits'] as $hit) {
            $mods[] = [
                'project' => (string) $hit['project_id'],
                'name' => (string) $hit['title'],
                'description' => (string) $hit['description'],
                'icon' => filled($hit['icon_url']) ? (string) $hit['icon_url'] : null,
                'downloads' => (int) $hit['downloads'],
            ];
        }

        return ['mods' => $mods, 'more' => $found['total_hits'] > $offset + 20];
    }

    /**
     * The jars in the server's mods folder. Those Modrinth knows by their fingerprint get a name,
     * icon and version; without Modrinth they are all listed by file name.
     *
     * @param  array{loader: string, version: string}|null  $target
     * @param  bool  $strict  Fail when Modrinth cannot name the jars, for a caller that acts on the answer.
     * @return list<array{file: string, size: int, project: string|null, name: string|null, icon: string|null, version: string|null, update: bool}>
     *
     * @throws ConnectionException When the node does not answer.
     * @throws RequestException
     * @throws ModrinthUnavailable Only when strict.
     */
    public static function installed(Server $server, ?array $target, bool $strict = false): array
    {
        $jars = (new NodeClient($server->node))->mods($server);
        $hashes = ['hashes' => array_column($jars, 'sha512'), 'algorithm' => 'sha512'];
        $known = $projects = $newer = [];

        try {
            if ($jars !== []) {
                $known = self::modrinth('post', '/version_files', $hashes);
            }
            if ($known !== []) {
                $projects = self::projects(array_column($known, 'project_id'));
                $newer = $target === null ? [] : self::modrinth('post', '/version_files/update', [
                    ...$hashes, 'loaders' => [$target['loader']], 'game_versions' => [$target['version']], 'version_types' => ['release'],
                ]);
            }
        } catch (ModrinthUnavailable $exception) {
            // The folder is still worth showing.
            throw_if($strict, $exception);
        }

        return array_map(function (array $jar) use ($known, $projects, $newer): array {
            $version = $known[$jar['sha512']] ?? null;
            $project = $projects[$version['project_id'] ?? ''] ?? null;

            return [
                'file' => $jar['name'],
                'size' => $jar['size'],
                'project' => $version['project_id'] ?? null,
                'name' => $project['title'] ?? null,
                'icon' => ($project['icon_url'] ?? null) ?: null,
                'version' => $version['version_number'] ?? null,
                // The newest release can be older than an installed beta.
                'update' => isset($version, $newer[$jar['sha512']]) && ($newer[$jar['sha512']]['date_published'] ?? '') > ($version['date_published'] ?? ''),
            ];
        }, $jars);
    }

    /**
     * Install the newest build of a mod for the target, replacing the jar of that mod if there
     * is one. Required dependencies that are not installed come along, except on CurseForge and
     * FTB packs: their jars are often unknown to Modrinth, and a second copy of a mod keeps the
     * server from starting, so there they are only named.
     *
     * @param  array{loader: string, version: string}  $target
     * @return array{installed: list<string>, missing: list<array{project: string, name: string}>}
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws ModrinthUnavailable
     * @throws ValidationException When the mod has no build for the target.
     */
    public static function install(Server $server, array $target, string $project, bool $players = false): array
    {
        $client = new NodeClient($server->node);
        // ponytail: one request, one mod at a time; make it a queued job if installs outgrow this.
        set_time_limit(300);
        // Strict: without knowing what is there, a dependency could be installed a second time.
        $have = array_column(array_filter(self::installed($server, $target, strict: true), fn (array $jar): bool => $jar['project'] !== null), 'file', 'project');
        $automatic = ! in_array($server->server_type, ['AUTO_CURSEFORGE', 'FTBA'], true);
        $queue = [$project];
        $installed = $missing = [];

        while ($queue !== []) {
            $next = array_shift($queue);

            try {
                $versions = self::modrinth('get', "/project/{$next}/version", [
                    'loaders' => json_encode([$target['loader']]), 'game_versions' => json_encode([$target['version']]), 'include_changelog' => 'false',
                ]);
                // Newest first, betas among them: a release when there is one.
                $version = Arr::first($versions, fn (array $version): bool => ($version['version_type'] ?? 'release') === 'release') ?? $versions[0] ?? null;

                if ($version === null && $next === $project) {
                    throw ValidationException::withMessages(['project' => __('This mod has no version for :loader :version.', $target)]);
                }
                $file = $version === null ? null : (Arr::first($version['files'], fn (array $file): bool => $file['primary']) ?? $version['files'][0]);
                if ($file !== null) {
                    $client->installMod($server, $file['url'], $file['filename'], $file['hashes']['sha512'], $players);
                }
            } catch (ConnectionException|RequestException|ModrinthUnavailable $exception) {
                // The mod itself is in place by now; a dependency that failed is reported, not fatal.
                throw_if($next === $project, $exception);
                $version = $file = null;
            }

            if ($version === null || $file === null) {
                $missing[] = $next;

                continue;
            }

            $installed[] = $id = $version['project_id'];

            if (! $players && isset($have[$id]) && $have[$id] !== $file['filename']) {
                $client->deleteFile($server, "mods/{$have[$id]}");
            }

            foreach ($version['dependencies'] as $dependency) {
                if ($dependency['dependency_type'] !== 'required') {
                    continue;
                }

                // Some name only the version they need; its project is what gets installed.
                $needed = $dependency['project_id'] ?? (isset($dependency['version_id']) ? self::versionProject($dependency['version_id']) : null);

                if ($needed !== null && ! isset($have[$needed])
                    && ! in_array($needed, [...$installed, ...$queue, ...$missing], true)) {
                    $automatic ? $queue[] = $needed : $missing[] = $needed;
                }
            }
        }

        $projects = self::projects([...$installed, ...$missing]);
        $name = fn (string $id): string => (string) ($projects[$id]['title'] ?? $id);

        return [
            'installed' => array_map($name, $installed),
            'missing' => array_map(fn (string $id): array => ['project' => $id, 'name' => $name($id)], $missing),
        ];
    }

    /**
     * Modrinth projects by id, for their titles and icons.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     *
     * @throws ModrinthUnavailable
     */
    private static function projects(array $ids): array
    {
        $projects = [];

        // In hundreds: the ids travel in the address, which has a length limit.
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $chunk) {
            $projects += array_column(self::modrinth('get', '/projects', ['ids' => json_encode($chunk)]), null, 'id');
        }

        return $projects;
    }

    private static function versionProject(string $version): ?string
    {
        try {
            return self::modrinth('get', "/version/{$version}")['project_id'] ?? null;
        } catch (ModrinthUnavailable) {
            return null;
        }
    }

    /**
     * Ask Modrinth, so that its failures can be told apart from the node's.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ModrinthUnavailable
     */
    private static function modrinth(string $method, string $path, array $data = []): mixed
    {
        try {
            return Modpacks::http()->{$method}(self::MODRINTH.$path, $data)->throw()->json();
        } catch (ConnectionException|RequestException $exception) {
            throw new ModrinthUnavailable(previous: $exception);
        }
    }

    /**
     * What a modpack runs on, read from the catalogue the pack came from.
     *
     * @return array{loader: string, version: string}|null
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws ModrinthUnavailable
     */
    private static function packTarget(Server $server): ?array
    {
        $project = (string) ($server->modpack['project'] ?? '');
        $version = (string) ($server->modpack['version'] ?? '');

        if ($server->server_type === 'AUTO_CURSEFORGE') {
            $file = Modpacks::http()
                ->withHeaders(['x-api-key' => (string) Setting::value('curseforge_key')])
                ->get('https://api.curseforge.com/v1/mods/search', ['gameId' => 432, 'classId' => 4471, 'slug' => $project])
                ->throw()
                ->json('data.0.latestFilesIndexes.0');

            return self::pair(self::CURSEFORGE_LOADERS[$file['modLoader'] ?? 0] ?? null, $file['gameVersion'] ?? null);
        }

        if ($server->server_type === 'FTBA') {
            $pack = "https://api.feed-the-beast.com/v1/modpacks/public/modpack/{$project}";
            $version = $version !== '' ? $version : (string) (Arr::last((array) Modpacks::http()->get($pack)->throw()->json('versions'))['id'] ?? '');
            $targets = array_column((array) Modpacks::http()->get("{$pack}/{$version}")->throw()->json('targets'), null, 'type');

            return self::pair($targets['modloader']['name'] ?? null, $targets['game']['version'] ?? null);
        }

        // A pasted link names the pack, and maybe a version, in its path.
        if (preg_match('#^https://modrinth\.com/modpack/([^/]+)(?:/version/([^/]+))?#', $project, $link)) {
            [$project, $version] = [$link[1], $link[2] ?? ''];
        }

        $found = self::modrinth('get', "/project/{$project}/version".($version !== '' ? "/{$version}" : ''));
        $found = $version !== '' ? $found : ($found[0] ?? []);

        return self::pair($found['loaders'][0] ?? null, array_slice((array) ($found['game_versions'] ?? []), -1)[0] ?? null);
    }

    /**
     * @return array{loader: string, version: string}|null
     */
    private static function pair(mixed $loader, mixed $version): ?array
    {
        return is_string($loader) && is_string($version) ? ['loader' => strtolower($loader), 'version' => $version] : null;
    }
}
