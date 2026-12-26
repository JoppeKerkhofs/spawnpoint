<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class NodeClient
{
    // States a node reports while it is busy with a backup or a restore.
    private const array BUSY = ['backing up', 'restoring'];

    public function __construct(private Node $node) {}

    /**
     * Get the live state of every server on every node, keyed by slug. "online" is false when
     * a node did not answer; its servers are then listed as "unknown".
     *
     * @return array{online: bool, servers: array<string, array{state: string, detail: string|null, players: array<string, mixed>|null, usage: array<string, mixed>|null, disk_bytes: int|null, last_backup: int|null, mods_changed: int, restarts: int}>}
     */
    public static function states(): array
    {
        $nodes = Node::all();
        $online = $nodes->isNotEmpty();
        $servers = [];

        foreach ($nodes as $node) {
            try {
                $servers += (new self($node))->servers();
                $node->forceFill(['last_seen_at' => now()])->save();
            } catch (ConnectionException|RequestException) {
                $online = false;

                // Nothing is known about this node's servers, which is not the same as them being offline.
                foreach ($node->servers()->pluck('slug') as $slug) {
                    $servers[$slug] = [
                        'state' => 'unknown', 'detail' => (string) __('The node :name did not answer.', ['name' => $node->name]),
                        'players' => null, 'usage' => null, 'disk_bytes' => null, 'last_backup' => null, 'mods_changed' => 0, 'restarts' => 0,
                    ];
                }
            }
        }

        return ['online' => $online, 'servers' => $servers];
    }

    /**
     * The state as pages get it: what the watcher (servers:broadcast) fetched a moment ago while
     * pages are open, so a reload after an announcement costs the nodes nothing, or else live.
     * A viewer gets the servers shared with them and no others.
     *
     * @return array{online: bool, servers: array<string, array{state: string, detail: string|null, players: array<string, mixed>|null, usage: array<string, mixed>|null, disk_bytes: int|null, last_backup: int|null, mods_changed: int, restarts: int}>}
     */
    public static function recentStates(User $user): array
    {
        $states = Cache::get('server-states') ?? self::states();

        if (! $user->isAdmin()) {
            $states['servers'] = array_intersect_key($states['servers'], Server::query()->visibleTo($user)->pluck('id', 'slug')->all());
        }

        return $states;
    }

    /**
     * Get the live state of the servers on this node, keyed by slug.
     *
     * @return array<string, array{state: string, detail: string|null, players: array<string, mixed>|null, usage: array<string, mixed>|null, disk_bytes: int|null, last_backup: int|null, mods_changed: int, restarts: int}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function servers(): array
    {
        $servers = [];

        foreach ($this->send('GET', '/servers')->json() as $server) {
            $servers[$server['slug']] = [
                'state' => $server['state'],
                'detail' => $server['detail'],
                // Only for a running server that answers: online, max and up to a dozen names.
                'players' => $server['players'] ?? null,
                // The latest sample of a running server: CPU percent and memory in bytes.
                'usage' => $server['usage'] ?? null,
                'disk_bytes' => $server['disk_bytes'] ?? null,
                // Unix seconds of the newest backup.
                'last_backup' => $server['last_backup'] ?? null,
                // Mod or plugin jars put in place since the server started, so not loaded yet.
                'mods_changed' => $server['mods_changed'] ?? 0,
                // How often Docker started it again after a crash, since it was last started by hand.
                'restarts' => $server['restarts'] ?? 0,
            ];
        }

        return $servers;
    }

    /**
     * Create the server's container, or recreate it with its current settings.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function apply(Server $server, bool $start = false, ?string $importHost = null): void
    {
        $this->send('PUT', "/servers/{$server->slug}", [
            ...(($picture = self::packPicture($server)) === null ? [] : ['icon' => $picture]),
            'hostname' => $server->hostname,
            'java_version' => $server->java_version,
            'server_type' => $server->server_type,
            'mc_version' => $server->mc_version,
            'memory_mb' => $server->memory_mb,
            'eula' => true,
            'motd' => $server->settings['motd'],
            'difficulty' => $server->settings['difficulty'],
            'mode' => $server->settings['mode'],
            'max_players' => $server->settings['max_players'],
            'modpack' => self::modpackReference($server),
            'modpack_version' => in_array($server->server_type, ['FTBA', 'AUTO_CURSEFORGE'], true) ? ($server->modpack['version'] ?? null) : null,
            'cf_api_key' => $server->server_type === 'AUTO_CURSEFORGE' ? Setting::value('curseforge_key') : null,
            'bluemap' => $server->bluemap_enabled,
            'ops' => $server->settings['ops'] ?? [],
            'whitelist' => $server->settings['whitelist_names'] ?? [],
            'whitelist_on' => (bool) ($server->settings['whitelist'] ?? false),
            'jvm_opts' => $server->settings['jvm_opts'] ?? '',
            'cpu_limit' => $server->settings['cpu_limit'] ?? null,
            'auto_restart' => (bool) ($server->settings['auto_restart'] ?? false),
            'offline_mode' => (bool) ($server->settings['offline_mode'] ?? false),
            'seed' => $server->settings['seed'] ?? null,
            // Only when the server is created: a world from the import folder to begin with.
            'import_host' => $importHost,
            'is_default' => $server->is_default,
            'start' => $start,
        ]);
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function power(Server $server, string $action): void
    {
        $this->send('POST', "/servers/{$server->slug}/{$action}");
    }

    /**
     * Run a console command on the server and return what it answered.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function command(Server $server, string $command): string
    {
        return $this->send('POST', "/servers/{$server->slug}/command", ['command' => $command])->body();
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function delete(Server $server): void
    {
        $this->send('DELETE', "/servers/{$server->slug}");
    }

    /**
     * Get the WebSocket address of a server's live console, with a token that is valid for one minute.
     */
    public function consoleUrl(Server $server, bool $write): string
    {
        $token = self::token('console', $this->node->token, $server->slug, now()->getTimestamp() + 60, $write);

        return preg_replace('/^http/', 'ws', $this->publicUrl())."/servers/{$server->slug}/console?token={$token}";
    }

    /**
     * Get the address the browser uploads to or downloads from, with a token that is valid for five minutes.
     *
     * @param  'upload'|'download'  $action
     * @param  'files'|'import'  $purpose  An import token only uploads the world zip of the Backups page.
     */
    public function fileUrl(Server $server, string $action, string $purpose = 'files'): string
    {
        $token = self::token($purpose, $this->node->token, $server->slug, now()->getTimestamp() + 300, $action === 'upload');

        return "{$this->publicUrl()}/servers/{$server->slug}/{$action}?token={$token}";
    }

    /**
     * Mint a browser token the way the Rust service verifies it (service/src/main.rs).
     *
     * @param  'console'|'files'|'import'  $purpose  A token for one purpose is refused for the other.
     */
    public static function token(string $purpose, string $key, string $slug, int $expiresAt, bool $write): string
    {
        $payload = bin2hex(json_encode(['slug' => $slug, 'exp' => $expiresAt, 'write' => $write], JSON_THROW_ON_ERROR));

        return $payload.'.'.hash_hmac('sha256', "{$purpose}\n".$payload, $key);
    }

    /**
     * List a folder in the server's data folder, folders first.
     *
     * @return list<array{name: string, dir: bool, size: int, modified: int}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function files(Server $server, string $path): array
    {
        return $this->send('GET', "/servers/{$server->slug}/files".self::query(['path' => $path]))->json();
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function readFile(Server $server, string $path): string
    {
        return $this->send('GET', "/servers/{$server->slug}/files/content".self::query(['path' => $path]))->body();
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function writeFile(Server $server, string $path, string $content): void
    {
        $this->send('PUT', "/servers/{$server->slug}/files/content".self::query(['path' => $path]), body: $content);
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function makeFolder(Server $server, string $path): void
    {
        $this->send('POST', "/servers/{$server->slug}/files/mkdir", ['path' => $path]);
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function renameFile(Server $server, string $from, string $to): void
    {
        $this->send('POST', "/servers/{$server->slug}/files/rename", ['from' => $from, 'to' => $to]);
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function deleteFile(Server $server, string $path): void
    {
        $this->send('DELETE', "/servers/{$server->slug}/files".self::query(['path' => $path]));
    }

    /**
     * Fetch a file of any size from the server's folder, for the panel itself. Streamed, the
     * body is read piece by piece instead of held in memory.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function download(Server $server, string $path, bool $stream = false): Response
    {
        $token = self::token('files', $this->node->token, $server->slug, now()->getTimestamp() + 60, false);

        return Http::connectTimeout(2)->timeout($stream ? 600 : 10)->withOptions(['stream' => $stream])
            ->get("{$this->node->base_url}/servers/{$server->slug}/download".self::query(['token' => $token, 'path' => $path]))
            ->throw();
    }

    /**
     * The jars in the server's mods folder, each with the fingerprint Modrinth knows it by.
     *
     * @return list<array{name: string, size: int, sha512: string}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function mods(Server $server): array
    {
        // Every jar is read to fingerprint it, which takes a while for a large pack.
        return $this->send('GET', "/servers/{$server->slug}/mods", timeout: 30)->json();
    }

    /**
     * The files chosen for players and the packs they always get, folders followed, each with its fingerprint.
     *
     * @return list<array{path: string, size: int, sha512: string}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function clientFiles(Server $server): array
    {
        $paths = [...($server->client_files ?? []), ...Server::PLAYER_FOLDERS];

        return $this->send('POST', "/servers/{$server->slug}/client-files", ['paths' => $paths], timeout: 30)->json();
    }

    /**
     * Have the node download a jar from Modrinth into the mods folder.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function installMod(Server $server, string $url, string $name, string $sha512, bool $players = false): void
    {
        // The node gives up after 50 seconds, so this never ends before the node does.
        // ponytail: the node answers once the jar is in place; make it a task if mods outgrow that.
        $this->send('POST', "/servers/{$server->slug}/mods", ['url' => $url, 'name' => $name, 'sha512' => $sha512, ...($players ? ['players' => true] : [])], timeout: 60);
    }

    /**
     * List a server's log files, newest first.
     *
     * @return list<array{name: string, size: int, modified: int}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function logs(Server $server): array
    {
        return $this->send('GET', "/servers/{$server->slug}/logs")->json();
    }

    /**
     * Read a log file, optionally only the lines that contain the search text.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function log(Server $server, string $name, string $search = ''): string
    {
        $query = $search === '' ? '' : self::query(['q' => $search]);

        return $this->send('GET', "/servers/{$server->slug}/logs/{$name}{$query}")->body();
    }

    /**
     * Sign a request the way the Rust service verifies it (service/src/main.rs).
     */
    public static function signature(string $token, int $timestamp, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', "{$timestamp}\n{$nonce}\n{$method}\n{$path}\n{$body}", $token);
    }

    /**
     * The modpack's picture for the Minecraft image to fetch as the server's own, used while
     * no server-icon.png exists. Only when the address answers: the image stops a server whose
     * picture it cannot download. Left out of the request otherwise, which a node from before
     * 1.6.2 needs.
     */
    public static function packPicture(Server $server): ?string
    {
        $address = $server->packPicture();

        try {
            // No redirects: the host was checked, where it would send us was not.
            return $address !== null && Http::connectTimeout(2)->timeout(4)->withoutRedirecting()->head($address)->successful() ? $address : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * What the node is told to install. A chosen Modrinth version goes in as a link to that version's
     * page, the one form the Minecraft image accepts for a fixed version.
     */
    private static function modpackReference(Server $server): ?string
    {
        $pack = $server->modpack;

        if ($pack === null) {
            return null;
        }

        return $server->server_type === 'MODRINTH' && filled($pack['version'] ?? null) && ! str_starts_with($pack['project'], 'https://')
            ? "https://modrinth.com/modpack/{$pack['project']}/version/{$pack['version']}"
            : $pack['project'];
    }

    /**
     * Get the memory of the machine the node runs on, in MB.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function hostMemoryMb(): int
    {
        return (int) $this->send('GET', '/host')->json('memory_mb');
    }

    /**
     * The memory of the node's host and how much of it is in use now, in MB. A node older
     * than 1.6.7 does not say what is in use.
     *
     * @return array{total_mb: int, used_mb: int|null}
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function hostMemory(): array
    {
        $host = $this->send('GET', '/host')->json();

        return ['total_mb' => (int) ($host['memory_mb'] ?? 0), 'used_mb' => $host['memory_used_mb'] ?? null];
    }

    /**
     * Where the node keeps backups, whether that folder can be written to now, and the folder
     * it uses while it cannot. Null from a node older than 1.6.7.
     *
     * @return array{path: string, reachable: bool, fallback: string|null}|null
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function backupFolder(): ?array
    {
        return $this->send('GET', '/host')->json('backup');
    }

    /**
     * List a server's backups, newest first.
     *
     * @return list<array{name: string, size: int, created: int, locked: bool, status: string, by: string|null, reason: string|null, fallback?: bool}>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function backups(Server $server): array
    {
        return $this->send('GET', "/servers/{$server->slug}/backups")->json();
    }

    /**
     * Start a backup; afterwards the node deletes unlocked ones beyond the newest few or older than the age limit.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function createBackup(Server $server, string $by): void
    {
        $response = $this->send('POST', "/servers/{$server->slug}/backups", [
            'keep' => $server->backup_keep,
            'max_age_days' => $server->backup_retention_days,
            'by' => $by,
        ]);

        // Recorded here, where every way to start a backup comes through.
        if ($response->json('fallback')) {
            ActivityLog::record('backup.fallback', $server, ['node' => $this->node->name]);
        }
    }

    /**
     * Wait until the node has finished the backup or the restore it was asked for.
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws RuntimeException
     */
    public function await(Server $server, int $timeout, int $poll = 5): void
    {
        $deadline = now()->addSeconds($timeout);

        do {
            sleep($poll);
            $live = $this->servers()[$server->slug] ?? [];
            $state = $live['state'] ?? 'offline';

            if ($state === 'error') {
                throw new RuntimeException($live['detail'] ?? (string) __('The node reported an error.'));
            }
        } while (in_array($state, self::BUSY, true) && now()->lt($deadline));

        if (in_array($state, self::BUSY, true)) {
            throw new RuntimeException((string) __('The node did not finish in time.'));
        }
    }

    /**
     * Stop the backup that is running.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function cancelBackup(Server $server): void
    {
        $this->send('DELETE', "/servers/{$server->slug}/backups/running");
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function restoreBackup(Server $server, string $name): void
    {
        $this->send('POST', "/servers/{$server->slug}/backups/{$name}/restore");
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function lockBackup(Server $server, string $name, bool $locked): void
    {
        $this->send('POST', "/servers/{$server->slug}/backups/{$name}/lock", ['locked' => $locked]);
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function deleteBackup(Server $server, string $name): void
    {
        $this->send('DELETE', "/servers/{$server->slug}/backups/{$name}");
    }

    /**
     * Get the address the browser downloads a backup from, with a token that is valid for five minutes.
     */
    public function backupUrl(Server $server, string $name): string
    {
        $token = self::token('files', $this->node->token, $server->slug, now()->getTimestamp() + 300, false);

        return "{$this->publicUrl()}/servers/{$server->slug}/backups/{$name}/download?token={$token}";
    }

    /**
     * The address another node downloads this backup from: the node's own, never the relay, and
     * with an hour on the token because a whole server can take a while to come over.
     */
    public function transferUrl(Server $server, string $name): string
    {
        $token = self::token('files', $this->node->token, $server->slug, now()->getTimestamp() + 3600, false);

        return "{$this->node->base_url}/servers/{$server->slug}/backups/{$name}/download?token={$token}";
    }

    /**
     * Have this node take over a server by downloading its archive from the node it is leaving.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function fetch(Server $server, string $url): void
    {
        $this->send('POST', "/servers/{$server->slug}/fetch", ['url' => $url]);
    }

    /**
     * List the worlds in the node's import folder, as paths inside it.
     *
     * @return list<string>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function imports(): array
    {
        return $this->send('GET', '/imports')->json();
    }

    /**
     * Replace the server's world with one from a zip in its folder or from the import folder.
     *
     * @param  'zip'|'host'  $source
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function importWorld(Server $server, string $source, string $path, bool $start = false): void
    {
        $this->send('POST', "/servers/{$server->slug}/import", ['source' => $source, 'path' => $path, 'start' => $start]);
    }

    /**
     * The address the browser uses for the node, which may differ from the one the panel uses.
     */
    private function publicUrl(): string
    {
        $public = config('panel.node_public_url');

        // Through the panel's own web server, which passes it on to the right node by its number.
        return filled($public) ? rtrim(url($public), '/').'/'.$this->node->id : $this->node->base_url;
    }

    /**
     * Build a query string that is signed exactly as it is sent.
     *
     * @param  array<string, string>  $parameters
     */
    public static function query(array $parameters): string
    {
        return '?'.http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, mixed>|null  $data  Sent as JSON, unless a raw body is given.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    private function send(string $method, string $path, ?array $data = null, string $body = '', int $timeout = 5): Response
    {
        $body = $data === null ? $body : json_encode($data, JSON_THROW_ON_ERROR);
        $timestamp = now()->getTimestamp();
        // Makes this request's signature its own, so the node can refuse one it has seen before.
        $nonce = bin2hex(random_bytes(16));

        return Http::baseUrl($this->node->base_url)
            ->connectTimeout(2)
            ->timeout($timeout)
            ->withHeaders([
                'X-Timestamp' => (string) $timestamp,
                'X-Nonce' => $nonce,
                'X-Signature' => self::signature($this->node->token, $timestamp, $nonce, $method, $path, $body),
            ])
            ->withBody($body, 'application/json')
            ->send($method, $path)
            ->throw();
    }
}
