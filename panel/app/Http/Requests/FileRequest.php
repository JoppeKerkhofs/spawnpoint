<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class FileRequest extends FormRequest
{
    // A path inside the server's folder: no parent steps, no backslashes, no control characters.
    // The Rust service checks again and also refuses symlinks that lead outside.
    public const string PATH = 'not_regex:/(^|\/)\.\.?(\/|$)|[\\\\\x00-\x1F\x7F]/';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    public function rules(): array
    {
        return [
            'path' => ['nullable', 'string', 'max:1000', self::PATH],
            'edit' => ['nullable', 'string', 'max:1000', self::PATH],
            'from' => ['nullable', 'string', 'max:1000', self::PATH],
            'to' => ['nullable', 'string', 'max:1000', self::PATH],
            // ponytail: one request to the node per item, hence the limit; a node endpoint for many if folders outgrow it.
            'paths' => ['nullable', 'array', 'max:1000'],
            'paths.*' => ['required', 'string', 'max:1000', self::PATH],
            'renames' => ['nullable', 'array', 'max:1000'],
            'renames.*.from' => ['required', 'string', 'max:1000', self::PATH],
            'renames.*.to' => ['required', 'string', 'max:1000', self::PATH],
            // The editor is for text files up to the size the Rust service will read back.
            'on' => ['nullable', 'boolean'],
            'content' => ['nullable', 'string', 'max:1048576'],
        ];
    }

    /**
     * Get a validated path without leading or trailing slashes.
     */
    public function path(string $key = 'path'): string
    {
        return trim((string) $this->validated($key), '/');
    }
}
