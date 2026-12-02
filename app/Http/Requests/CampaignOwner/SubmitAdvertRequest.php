<?php

namespace App\Http\Requests\CampaignOwner;

use App\Models\TokenType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitAdvertRequest extends FormRequest
{
    private const FULL_IMAGE_SOURCE_LIMIT = 10;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('type')) {
            $this->merge([
                'type' => TokenType::normalizeMediaType((string) $this->input('type')),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'nullable', 'uuid', 'exists:users,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'target_audience' => ['nullable', 'json'],
            'target_reach' => ['required', 'integer', 'min:1', 'max:1000000'],
            'type' => ['required', 'string', Rule::in(array_keys(TokenType::mediaOptions()))],
            'video_duration_seconds' => ['required_if:type,VIDEO', 'nullable', 'integer', 'min:1'],

            'images' => ['required_if:type,IMAGE,ADS_IMAGE', 'nullable', 'array', 'min:1', 'max:'.($this->input('type') === TokenType::IMAGE ? self::FULL_IMAGE_SOURCE_LIMIT : 1)],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],

            'videos' => ['required_if:type,VIDEO', 'nullable', 'array', 'min:1', 'max:1'],
            'videos.*' => ['file', 'mimes:mp4,mov,avi,webm', 'max:51200'],
        ];
    }

    public function messages(): array
    {
        return [
            'target_reach.required' => 'Enter the number of people you want this advert to reach.',
            'video_duration_seconds.required_if' => 'Video duration is required to calculate Gold token usage.',
            'images.required_if' => 'Upload an image for an image campaign.',
            'images.max' => match ($this->input('type')) {
                TokenType::IMAGE => 'A full image advert supports up to '.self::FULL_IMAGE_SOURCE_LIMIT.' source images for one final banner.',
                TokenType::ADS_IMAGE => 'An Ads image advert supports one source image per submission.',
                default => 'This advert type supports one source image per submission.',
            },
            'videos.required_if' => 'Upload a video for a video campaign.',
            'videos.max' => 'A video advert currently supports one video per submission.',
        ];
    }
}
