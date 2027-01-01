<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Approvals;

use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\PublishingStudio\Data\Approvals\WaitingChangeData;
use Capell\PublishingStudio\Support\WorkspaceDiffPresenter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * What the draft of a live page changes for visitors, for whoever decides about it. Words are compared; any other part
 * of the draft, such as the layout, is named.
 *
 * @method static list<WaitingChangeData> run(Model $record, PageDraft $draft)
 */
final class DescribeWaitingChangesAction
{
    use AsFake;
    use AsObject;

    private const string FORM = 'form';

    private const int LONGEST = 400;

    /** Letters shown before the first change in a long text. */
    private const int LEAD = 60;

    /** What the page form fills in by itself where a page has nothing stored, which is no change of anybody's. */
    private const array FILLED_IN = ['meta.show_hero' => true, 'meta.image_source.type' => 'media'];

    public function __construct(private readonly PageDraftParts $parts, private readonly WorkspaceDiffPresenter $labels) {}

    /** @return list<WaitingChangeData> */
    public function handle(Model $record, PageDraft $draft): array
    {
        $changes = [];

        foreach ($draft->parts ?? [] as $key => $part) {
            $found = $key === self::FORM ? $this->inForm($record, $part) : [];
            // The form can change more than words, and whoever decides has to know that there is more to look at.
            $isMore = $found === [] || ($key === self::FORM && $this->changesMoreThanWords($record, $part));
            $names = $isMore ? $this->names($this->parts->all()[$key] ?? null, $part) : [];

            array_push($changes, ...$found, ...array_map(static fn (string $name): WaitingChangeData => new WaitingChangeData($name), $names));
        }

        return $changes;
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return list<WaitingChangeData>
     */
    private function inForm(Model $record, array $form): array
    {
        $changes = $this->between(['name' => $record->getAttribute('name')], Arr::only($form, ['name']));
        $stored = method_exists($record, 'translations') ? $record->translations()->with('language')->get() : new Collection;

        foreach (is_array($form['translations'] ?? null) ? $form['translations'] : [] as $words) {
            $live = is_array($words) && is_numeric($words['id'] ?? null) ? $stored->find((int) $words['id']) : null;

            if (! is_array($words) || ! $live instanceof Model) {
                continue;
            }

            $language = $stored->count() > 1 ? data_get($live, 'language.name') : null;
            $changes = [...$changes, ...$this->between($live->attributesToArray(), Arr::only($words, ['title', 'content', 'meta']), is_string($language) ? $language : null)];
        }

        return $changes;
    }

    /**
     * Whether the form also has another setting of the page, such as its parent or layout, or words in a new language.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function changesMoreThanWords(Model $record, array $form): bool
    {
        $live = $record->attributesToArray();
        // The words are compared one by one, and a date is written in another way in the form.
        $typed = Arr::except(array_intersect_key($form, $live), ['name', 'translations', ...$record->getDates(), ...$this->dateFields($record)]);
        $stored = Arr::dot($this->withTexts(array_intersect_key($live, $typed))) + self::FILLED_IN;

        foreach (Arr::dot($this->withTexts($typed)) as $path => $value) {
            if ($this->setting($stored[$path] ?? null) !== $this->setting($value)) {
                return true;
            }
        }

        $languages = method_exists($record, 'translations') ? $record->translations()->pluck('id')->all() : [];

        return array_any(
            is_array($form['translations'] ?? null) ? $form['translations'] : [],
            static fn (mixed $words): bool => is_array($words) && ! in_array((int) (is_numeric($words['id'] ?? null) ? $words['id'] : 0), array_map(intval(...), $languages), true),
        );
    }

    /** @return list<string> */
    private function dateFields(Model $record): array
    {
        return array_keys(array_filter($record->getCasts(), static fn (mixed $cast): bool => is_string($cast) && preg_match('/date|timestamp/i', $cast) === 1));
    }

    /** Nothing chosen, switched off and 0 are kept in more than one way. */
    private function setting(mixed $value): string
    {
        $text = $this->text($value);

        return $text === '0' ? '' : $text;
    }

    /**
     * @param  array<array-key, mixed>  $live
     * @param  array<array-key, mixed>  $words
     * @return list<WaitingChangeData>
     */
    private function between(array $live, array $words, ?string $language = null): array
    {
        $changes = [];
        $live = Arr::dot($this->withTexts($live));

        foreach (Arr::dot($this->withTexts($words)) as $path => $value) {
            $before = $this->text($live[$path] ?? null);
            $after = $this->text($value);
            $hasOtherWords = $before !== $after;
            $isReformatted = Str::afterLast((string) $path, '.') === 'title_html' && ($live[$path] ?? '') !== ($value ?? '');

            // A link, a picture or the formatting of the big heading can change while the words stay: then the field is named.
            if ($hasOtherWords || $isReformatted || $this->targets($live[$path] ?? null) !== $this->targets($value)) {
                $name = $this->labels->fieldLabel(Str::afterLast((string) $path, '.'));
                $changes[] = new WaitingChangeData(
                    $language === null ? $name : $name . ' (' . $language . ')',
                    $hasOtherWords ? $this->excerpt($before, $after) : null,
                    $hasOtherWords ? $this->excerpt($after, $before) : null,
                );
            }
        }

        return $changes;
    }

    /**
     * The form keeps rich text as a tree of nodes. Here it is one text again, like the stored one.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function withTexts(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            ! is_array($value) => $value,
            ($value['type'] ?? null) === 'doc' => $this->nodeHtml($value),
            default => $this->withTexts($value),
        }, $values);
    }

    /** @param  array<array-key, mixed>  $node */
    private function nodeHtml(array $node): string
    {
        $html = is_string($node['text'] ?? null) ? e($node['text']) : '';

        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            $html .= is_array($child) ? $this->nodeHtml($child) : '';
        }

        foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
            $address = data_get($mark, 'attrs.href');
            $html = is_string($address) ? '<a href="' . e($address) . '">' . $html . '</a>' : $html;
        }

        $type = $node['type'] ?? null;
        $picture = $type === 'image' ? data_get($node, 'attrs.src') : null;

        return match (true) {
            is_string($picture) => '<img src="' . e($picture) . '">',
            $type === 'hardBreak' => '<br>',
            $type === 'text', $type === 'doc' => $html,
            default => $html . '</p>',
        };
    }

    /** What a visitor reads of it, without the markup. */
    private function text(mixed $value): string
    {
        $text = is_scalar($value) ? (is_bool($value) ? ($value ? '1' : '') : (string) $value) : '';
        // How a text that nobody has written yet is stored.
        $text = $text === '[]' ? '' : $text;
        $text = html_entity_decode(strip_tags((string) preg_replace('~<(?:br|/p|/h[1-6]|/li|/div|/t[dh]|/blockquote|/pre)[^>]*>~i', '$0 ', $text)), ENT_QUOTES | ENT_HTML5);

        return Str::squish($text);
    }

    /** @return list<string> Where the links lead and which pictures are shown, in order. */
    private function targets(mixed $value): array
    {
        preg_match_all('~<(?:a|img)\b[^>]*?\s(?:href|src)=(["\'])(.*?)\1~is', is_string($value) ? $value : '', $found);

        return array_map(static fn (string $target): string => html_entity_decode($target, ENT_QUOTES | ENT_HTML5), $found[2]);
    }

    /** The part with the change: a long text starts shortly before the first letter that differs. */
    private function excerpt(string $text, string $other): string
    {
        if (mb_strlen($text) <= self::LONGEST) {
            return $text;
        }

        // Both are UTF-8, so the letters up to the first different byte are the same number in each.
        $same = mb_strlen(mb_strcut($text, 0, strspn($text ^ $other, "\0")));
        $start = max(0, $same - self::LEAD);

        return ($start > 0 ? '…' : '') . Str::limit(mb_substr($text, $start), self::LONGEST);
    }

    /**
     * @param  array<array-key, mixed>  $part
     * @return list<string>
     */
    private function names(?PageDraftPart $kind, array $part): array
    {
        if (! $kind instanceof PageDraftPart) {
            return [];
        }

        $names = is_callable([$kind, 'changes']) ? $kind->changes($part) : [];

        return is_array($names) && $names !== [] ? array_values(array_filter($names, is_string(...))) : [$kind->name()];
    }
}
