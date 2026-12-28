<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Names the live records a workspace would overwrite, so the person deciding
 * can go and look at them.
 *
 * @method static list<string> run(array<class-string<Model>, array<int, string>> $conflicts, array<class-string<Model>, array<string, list<string>>> $differences = [])
 */
final class DescribeLiveEditConflictsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<class-string<Model>, array<int, string>>  $conflicts
     * @param  array<class-string<Model>, array<string, list<string>>>  $differences  what differs about each, where that is known
     * @return list<string>
     */
    public function handle(array $conflicts, array $differences = []): array
    {
        $names = [];

        foreach ($conflicts as $modelClass => $uuids) {
            foreach ($uuids as $uuid) {
                $name = $modelClass === Translation::class
                    ? $this->translationName($uuid)
                    : $this->recordName($modelClass, $this->find($modelClass, UpdateLiveRow::handles($modelClass) ? 'id' : 'uuid', $uuid));
                $differs = array_map(static fn (string $part): string => __('capell-publishing-studio::workspace.live_edit_conflict.differs.' . $part), $differences[$modelClass][$uuid] ?? []);
                $names[] = $differs === [] ? $name : sprintf('%s (%s)', $name, implode(', ', $differs));
            }
        }

        return array_values(array_unique($names));
    }

    /** A translation is named by its `{type}:{id}:{language}` key. */
    private function translationName(string $key): string
    {
        [$morph, $ownerId, $languageId] = array_pad(explode(':', $key), 3, '');
        $ownerClass = Relation::getMorphedModel($morph) ?? $morph;
        $language = Language::query()->withoutGlobalScopes()->whereKey($languageId)->value('name');

        $name = is_a($ownerClass, Model::class, true)
            ? $this->recordName($ownerClass, $this->find($ownerClass, (new $ownerClass)->getKeyName(), $ownerId))
            : Str::headline($morph);

        return is_string($language) && $language !== '' ? sprintf('%s (%s)', $name, $language) : $name;
    }

    private function find(string $modelClass, string $column, string $value): ?Model
    {
        /** @var class-string<Model> $modelClass */
        return $modelClass::query()->withoutGlobalScopes()->where($column, $value)->orderByDesc((new $modelClass)->getKeyName())->first();
    }

    private function recordName(string $modelClass, ?Model $record): string
    {
        $type = Str::headline(class_basename($modelClass));

        foreach (['name', 'title', 'key'] as $attribute) {
            $value = $record?->getAttributes()[$attribute] ?? null;

            if (is_string($value) && $value !== '') {
                return sprintf('%s “%s”', $type, $value);
            }
        }

        return $type;
    }
}
