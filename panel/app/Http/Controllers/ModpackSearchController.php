<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Setting;
use App\Services\Modpacks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ModpackSearchController extends Controller
{
    /**
     * Search Modrinth or CurseForge for modpacks, for the picker in the server forms.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate([
            'platform' => ['required', Rule::in(Server::PACK_TYPES)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(Modpacks::SORTS)],
            // CurseForge answers nothing past ten thousand.
            'offset' => ['nullable', 'integer', 'between:0,9980'],
        ]);

        if ($input['platform'] === 'AUTO_CURSEFORGE' && blank(Setting::value('curseforge_key'))) {
            return response()->json(['message' => __('CurseForge needs CURSEFORGE_API_KEY in the panel environment.')], 422);
        }

        try {
            return response()->json(['packs' => Modpacks::search($input['platform'], (string) ($input['q'] ?? ''), $input['sort'] ?? 'relevance', (int) ($input['offset'] ?? 0))]);
        } catch (ConnectionException|RequestException $exception) {
            $refusedKey = $input['platform'] === 'AUTO_CURSEFORGE' && $exception instanceof RequestException && $exception->response->status() === 403;

            return response()->json(['message' => $refusedKey
                ? __('CurseForge refused the API key saved in the panel settings.')
                : __('The modpack list could not be loaded.')], 502);
        }
    }

    /**
     * List the versions of one pack, so a specific one can be installed instead of the newest.
     */
    public function versions(Request $request): JsonResponse
    {
        $input = $request->validate([
            'platform' => ['required', Rule::in(Server::PACK_TYPES)],
            // A slug or number only: it becomes part of an address on the platform's API.
            'project' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        try {
            return response()->json(['versions' => Modpacks::versions($input['platform'], $input['project'])]);
        } catch (ConnectionException|RequestException) {
            return response()->json(['versions' => []]);
        }
    }

    /**
     * The name and picture of the pack behind a pasted Modrinth link, so the form can show what was pasted.
     */
    public function lookup(Request $request): JsonResponse
    {
        $input = $request->validate(['link' => ['required', 'string', 'max:200', 'regex:/^https:\/\/modrinth\.com\/[A-Za-z0-9._\/-]+$/']]);

        try {
            return response()->json(Modpacks::fromLink($input['link']) ?? abort(404));
        } catch (ConnectionException|RequestException) {
            abort(404);
        }
    }
}
