<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Support\RecordSites;
use Illuminate\Database\Eloquent\Model;

/** @param  Closure(Site): Model  $recordOn */
it('finds the sites a record is on', function (Closure $recordOn, array $names, bool $everySite): void {
    [$blog] = [Site::factory()->createOne(['name' => 'Blog']), Site::factory()->createOne(['name' => 'Shop'])];
    $record = $recordOn($blog);
    $sites = new RecordSites;
    $record->exists ? $sites->add($record::class, [$record->getKey()]) : $sites->addRows([$record]);

    expect($sites->sites()->pluck('name')->all())->toBe($names)
        ->and($sites->areEverySite())->toBe($everySite);
})->with([
    'a site' => [fn (Site $site): Model => $site, ['Blog'], false],
    'a picture of the words of a page' => [function (Site $site): Model {
        $words = Page::factory()->withTranslations()->createOne(['site_id' => $site->id])->translations()->firstOrFail();

        return Media::factory()->createOne(['model_type' => $words->getMorphClass(), 'model_id' => $words->id]);
    }, ['Blog'], false],
    'words that are not stored now' => [fn (Site $site): Model => (new Translation)->forceFill(['translatable_type' => 'site', 'translatable_id' => $site->id]), ['Blog'], false],
    'words of a page that is gone' => [fn (): Model => (new Translation)->forceFill(['translatable_type' => 'page', 'translatable_id' => 4040]), [], false],
    'words of a record whose type no installed package knows' => [fn (): Model => (new Translation)->forceFill(['translatable_type' => 'record_of_a_removed_package', 'translatable_id' => 1]), ['Blog', 'Shop'], true],
    'words that belong to nothing' => [fn (): Model => (new Translation)->forceFill(['translatable_type' => null, 'translatable_id' => null]), ['Blog', 'Shop'], true],
    'a theme' => [fn (): Model => Theme::factory()->createOne(), ['Blog', 'Shop'], true],
]);
