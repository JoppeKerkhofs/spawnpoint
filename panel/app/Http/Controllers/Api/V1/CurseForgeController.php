<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Modpacks;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\Rule;

/**
 * CurseForge for a launcher's own pack browser, without a server: only the panel's key may ask.
 */
class CurseForgeController extends Controller implements HasMiddleware
{
    /**
     * @return list<Closure>
     */
    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            abort_if(blank(Setting::value('curseforge_key')), 409, (string) __('CurseForge packs need CURSEFORGE_API_KEY in the panel environment.'));

            return $next($request);
        }];
    }

    /**
     * Search the packs, twenty at a time, most downloaded first unless another order is asked.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(Modpacks::SORTS)],
            'offset' => ['nullable', 'integer', 'between:0,9980'],
        ]);

        return response()->json(['packs' => Modpacks::search('AUTO_CURSEFORGE', (string) ($data['q'] ?? ''), $data['sort'] ?? 'downloads', (int) ($data['offset'] ?? 0))]);
    }

    /**
     * The versions of one pack, newest first.
     */
    public function versions(string $pack): JsonResponse
    {
        return response()->json(['versions' => Modpacks::curseforgeVersions($pack)]);
    }

    /**
     * Where one pack is downloaded: "file" picks a version, without it the newest.
     */
    public function show(Request $request, string $pack): JsonResponse
    {
        $data = $request->validate(['file' => ['nullable', 'integer', 'min:1']]);
        $found = Modpacks::curseforgePack($pack, isset($data['file']) ? (string) $data['file'] : null);

        return $found === null ? abort(404) : response()->json($found);
    }

    /**
     * Where the files of a pack are downloaded, by their numbers in its manifest.json.
     */
    public function files(Request $request): JsonResponse
    {
        $data = $request->validate(['files' => ['required', 'array', 'max:2000'], 'files.*' => ['integer', 'min:1']]);

        return response()->json(['files' => Modpacks::curseforgeFiles(array_map(intval(...), array_values($data['files'])))]);
    }
}
