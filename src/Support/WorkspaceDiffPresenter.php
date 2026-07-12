<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class WorkspaceDiffPresenter
{
    /** @var list<string> */
    private const INTERNAL_FIELDS = [
        'id',
        'uuid',
        '_lft',
        '_rgt',
        'admin',
        'content_structure_override',
        'created_by',
        'updated_by',
        'deleted_by',
        'depth',
        'order',
        'meta',
        'translatable_type',
        'workspace_id',
        'shadowed_by_workspace_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * @param  Collection<int, array<string, mixed>>  $diffs
     * @return Collection<int, array<string, mixed>>
     */
    public function present(Collection $diffs): Collection
    {
        return $diffs->map(function (array $diff): array {
            $attributes = collect($diff['attributes'])
                ->reject(fn (array $attribute, string $field): bool => $this->isInternalField($field))
                ->reject(fn (array $attribute): bool => $attribute['status'] === 'added'
                    && in_array($attribute['value'] ?? null, [null, '', []], true))
                ->map(fn (array $attribute, string $field): array => [
                    ...$attribute,
                    'label' => $this->fieldLabel($field),
                ])
                ->all();

            return [
                ...$diff,
                'label' => $this->recordLabel($diff, $attributes),
                'attributes' => $attributes,
            ];
        })->filter(fn (array $diff): bool => $diff['attributes'] !== [])->values();
    }

    public function isInternalField(string $field): bool
    {
        return in_array($field, self::INTERNAL_FIELDS, true)
            || str_ends_with($field, '_id');
    }

    public function fieldLabel(string $field): string
    {
        $key = 'capell-publishing-studio::compare.fields.' . $field;
        $translated = __($key);

        return $translated === $key ? Str::headline($field) : $translated;
    }

    /**
     * @param  array<string, mixed>  $diff
     * @param  array<string, array<string, mixed>>  $attributes
     */
    private function recordLabel(array $diff, array $attributes): string
    {
        $model = $diff['model'];
        $modelLabel = is_a($model, Model::class, true)
            ? Str::headline(class_basename($model))
            : __('capell-publishing-studio::compare.content_record');

        foreach (['title', 'name', 'slug'] as $field) {
            $attribute = $attributes[$field] ?? null;
            $value = $attribute['after'] ?? $attribute['value'] ?? $attribute['before'] ?? null;

            if (is_string($value) && $value !== '') {
                return $modelLabel . ': ' . Str::limit(strip_tags($value), 80);
            }
        }

        return $modelLabel;
    }
}
