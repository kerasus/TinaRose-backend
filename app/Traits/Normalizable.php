<?php

namespace App\Traits;

use App\Utils\TextNormalizer;

trait Normalizable
{
    /**
     * Boot the trait: normalize attributes on creating and updating.
     */
    protected static function bootNormalizable(): void
    {
        static::creating(function ($model) {
            $model->normalizeNormalizableAttributes();
        });

        static::updating(function ($model) {
            $model->normalizeNormalizableAttributes();
        });
    }

    /**
     * نرمالایز کردن ویژگی‌های تعریف‌شده در $normalizable
     * کلاس مدل باید property $normalizable را تعریف کند:
     * protected $normalizable = ['name', 'code'];
     */
    protected function normalizeNormalizableAttributes(): void
    {
        $normalizable = $this->normalizable ?? [];

        if (empty($normalizable)) {
            return;
        }

        foreach ($normalizable as $field) {
            if ($this->{$field} !== null && is_string($this->{$field})) {
                $this->{$field} = TextNormalizer::normalize($this->{$field});
            }
        }
    }
}
