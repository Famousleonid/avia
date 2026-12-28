<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $user = $this->user();
        $max = $this->routeIs('api.mobile.*') ? 102400 : 2048;

        // Mobile clients can send the current team even when the field is read-only.
        $team = $user->canChangeOwnTeam()
            ? ['required', 'integer', 'exists:teams,id']
            : ($user->team_id === null ? ['prohibited'] : ['sometimes', 'required', 'integer', 'in:'.$user->team_id]);

        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'birthday' => ['nullable', 'string'],
            'stamp' => ['required', 'string', 'max:255'],
            'team_id' => $team,
            'file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$max],
        ];
    }

    public function messages(): array
    {
        return [
            'team_id.in' => 'Ask an administrator to change your team.',
            'team_id.prohibited' => 'Ask an administrator to assign your team.',
        ];
    }
}
