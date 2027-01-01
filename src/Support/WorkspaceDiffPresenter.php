<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class WorkspaceDiffPresenter
{
    /** @var list<string> */
    private const array INTERNAL_FIELDS = [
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
     * @param  iterable<int, mixed>  $diffs
     * @return Collection<int, non-empty-array<string, mixed>>
     */
    public function present(iterable $diffs): Collection
    {
        $presented = [];

        foreach ($diffs as $diff) {
            if (! is_array($diff)) {
                continue;
            }

            $rawAttributes = $diff['attributes'] ?? [];
            $attributes = [];

            if (is_array($rawAttributes)) {
                foreach ($rawAttributes as $field => $attribute) {
                    if (! is_string($field) || ! is_array($attribute) || $this->isInternalField($field)) {
                        continue;
                    }

                    if (($attribute['status'] ?? null) === 'added' && in_array($attribute['value'] ?? null, [null, '', []], true)) {
                        continue;
                    }

                    $attributes[$field] = [...$attribute, 'label' => $this->fieldLabel($field)];
                }
            }

            if ($attributes === []) {
                continue;
            }

            $presentedDiff = [];
            foreach ($diff as $key => $value) {
                if (is_string($key)) {
                    $presentedDiff[$key] = $value;
                }
            }

            $presentedDiff['label'] = $this->recordLabel($diff, $attributes);
            $presentedDiff['attributes'] = $attributes;
            $presented[] = $presentedDiff;
        }

        return collect($presented)->map(fn (array $diff): array => $this->normalizePresentedDiff($diff));
    }

    public function isInternalField(string $field): bool
    {
        return in_array($field, self::INTERNAL_FIELDS, true)
            || str_ends_with($field, '_id');
    }

    public function fieldLabel(string $field): string
    {
        if ($field === 'title_html') {
            return (string) __('capell-publishing-studio::compare.fields.title_html');
        }

        $key = 'capell-publishing-studio::compare.fields.' . $field;
        $translated = __($key);

        return $translated === $key ? Str::headline($field) : $translated;
    }

    /**
     * @param  non-empty-array<string, mixed>  $diff
     * @return non-empty-array<string, mixed>
     */
    private function normalizePresentedDiff(array $diff): array
    {
        return $diff;
    }

    /**
     * @param  array<string, mixed>  $diff
     * @param  array<string, array<string, mixed>>  $attributes
     */
    private function recordLabel(array $diff, array $attributes): string
    {
        $model = $diff['model'] ?? null;
        $modelLabel = (is_object($model) || is_string($model)) && is_a($model, Model::class, true)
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
