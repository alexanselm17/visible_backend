<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AdvertSubmission extends Model
{
    protected $table = 'advert_submissions';

    protected $fillable = [
        'campaign_id',
        'submitted_by',
        'capital_invested',
        'name',
        'description',
        'target_audience',
        'target_reach',
        'type',
        'layout',
        'token_type_id',
        'tokens_reserved',
        'tokens_spent',
        'media_units',
        'reach_units',
        'people_per_token_snapshot',
        'seconds_per_token_snapshot',
        'video_duration_seconds',
        'final_video_duration_seconds',
        'tokens_refunded_at',
        'final_image_path',
        'final_video_path',
        'final_thumbnail_path',
        'status',
        'designed_by',
        'designed_at',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $casts = [
        'target_audience' => 'array',
        'target_reach' => 'integer',
        'capital_invested' => 'decimal:2',
        'tokens_reserved' => 'integer',
        'tokens_spent' => 'integer',
        'media_units' => 'integer',
        'reach_units' => 'integer',
        'people_per_token_snapshot' => 'integer',
        'seconds_per_token_snapshot' => 'integer',
        'video_duration_seconds' => 'integer',
        'final_video_duration_seconds' => 'integer',
        'tokens_refunded_at' => 'datetime',
    ];

    protected $appends = [
        'original_images',
        'original_videos',
        'final_image_url',
        'final_video_url',
        'final_thumbnail_url',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }
        });
    }

    public function media()
    {
        return $this->hasMany(AdvertSubmissionMedia::class, 'submission_id')
            ->orderBy('sort_order');
    }

    public function getOriginalImagesAttribute()
    {
        return $this->relationLoaded('media')
            ? $this->media->where('type', 'IMAGE')->values()
            : [];
    }

    public function getOriginalVideosAttribute()
    {
        return $this->relationLoaded('media')
            ? $this->media->where('type', 'VIDEO')->values()
            : [];
    }

    public function getFinalImageUrlAttribute()
    {
        return $this->final_image_path ? asset('storage/'.$this->final_image_path) : null;
    }

    public function getFinalVideoUrlAttribute()
    {
        return $this->final_video_path ? asset('storage/'.$this->final_video_path) : null;
    }

    public function getFinalThumbnailUrlAttribute()
    {
        return $this->final_thumbnail_path ? asset('storage/'.$this->final_thumbnail_path) : null;
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function designer()
    {
        return $this->belongsTo(User::class, 'designed_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function tokenType()
    {
        return $this->belongsTo(TokenType::class, 'token_type_id');
    }

    public function tokenHold()
    {
        return $this->hasOne(TokenHold::class, 'advert_submission_id');
    }
}
