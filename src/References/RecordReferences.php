<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;

/**
 * The columns that can refer to a record of any type, by type and id or
 * inside JSON. A table may belong to a package that is not installed; it is
 * skipped then. A package adds its own with {@see self::register()}, and a
 * column only one record type is referred to by goes in that type's
 * {@see RecordRule}.
 */
final class RecordReferences
{
    /** Layout Builder keeps the items of a removed widget at this number and up, where no page shows them. */
    private const int ITEMS_KEPT_ASIDE_FROM = 1_000_000;

    /** @var array<string, RecordReference> */
    private static array $registered = [];

    public static function register(RecordReference ...$references): void
    {
        foreach ($references as $reference) {
            self::$registered[$reference->name()] = $reference;
        }
    }

    /** Used in tests to reset state between cases. Not for production use. */
    public static function reset(): void
    {
        self::$registered = [];
    }

    /** @return list<RecordReference> */
    public static function shared(): array
    {
        return array_values([...self::firstParty(), ...self::$registered]);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<RecordReference>
     */
    public static function for(string $modelClass, ReferenceKind $kind): array
    {
        $rule = (WorkspaceRegistry::all()[$modelClass] ?? null)?->rule;

        return array_values(array_filter(
            [...self::shared(), ...$rule->references ?? []],
            static fn (RecordReference $reference): bool => $reference->kind === $kind
                && ! in_array($reference->name(), $rule->copiedWithDraft ?? [], true),
        ));
    }

    /**
     * What a type column may hold for a record: its short name, or its class in rows stored before it had one.
     *
     * @return list<string>
     */
    public static function typesOf(Model $record): array
    {
        try {
            return array_values(array_unique([$record->getMorphClass(), $record::class]));
        } catch (ClassMorphViolationException) {
            return [$record::class];
        }
    }

    /** @return array<string, RecordReference> */
    private static function firstParty(): array
    {
        $references = [
            RecordReference::link('widget_assets', 'asset')->keptAsideFrom('occurrence', self::ITEMS_KEPT_ASIDE_FROM),
            RecordReference::link('navigation_page_references', 'pageable'),
            RecordReference::link('comments', 'commentable'),
            RecordReference::link('notes', 'subject'),
            RecordReference::link('capell_polls', 'pageable'),
            RecordReference::link('capell_ai_provenance', 'pageable'),
            RecordReference::link('ai_generation_histories', 'pageable'),
            RecordReference::link('experiments', 'subject'),
            RecordReference::link('live_chat_knowledge_documents', 'source'),
            RecordReference::link('public_action_submissions', 'source'),
            RecordReference::link('asset_attachments', 'asset'),
            RecordReference::link('document_lifecycle_documents', 'documentable'),
            RecordReference::link('page_drafts', 'record'),
            RecordReference::link('publishing_approval_requests', 'record'),
            RecordReference::link('content_graph_edges', 'source'),
            RecordReference::link('content_graph_edges', 'target'),

            RecordReference::content('widget_assets', 'pageable', place: null)->keptAsideFrom('occurrence', self::ITEMS_KEPT_ASIDE_FROM)->copiedToDraft(onlyWhenHeard: true)->comparedBy('order', 'meta'),
            RecordReference::content('taggables', 'taggable', rowKey: 'tag_id')->copiedToDraft(),
            RecordReference::content('page_role_restrictions', 'restrictable')->copiedToDraft(),
            RecordReference::content('media', 'model', place: ['collection_name']),
            RecordReference::content('asset_attachments', 'related'),

            RecordReference::json('navigations', 'items'),
            RecordReference::json('widget_assets', 'meta'),
            RecordReference::json('widgets', 'meta'),
            RecordReference::json('layouts', 'containers'),
            RecordReference::json('translations', 'content'),
            RecordReference::json('translations', 'meta'),
            RecordReference::json('pages', 'meta'),
            RecordReference::json('sections', 'meta'),
            RecordReference::json('articles', 'meta'),
            RecordReference::json('events', 'meta'),
            RecordReference::json('sites', 'meta'),

            RecordReference::stays('translations', 'translatable', "PageWords decides language by language; a section's draft has its own words"),
            RecordReference::stays('page_urls', 'pageable', 'PageWords decides address by address'),
            RecordReference::stays('activity_log', 'subject', 'history'),
            RecordReference::stays('publishing_revisions', 'revisionable', 'history'),
            RecordReference::stays('publishing_scheduler_events', 'source', 'history'),
            RecordReference::stays('deletion_batches', 'root', 'history'),
            RecordReference::stays('deletion_batch_records', 'model', 'history'),
            RecordReference::stays('contact_activities', 'subject', 'history'),
            RecordReference::stays('contact_leads', 'source', 'history: the page as it was when the lead came in'),
            RecordReference::stays('contacts', 'source', 'history: the page as it was when the contact came in'),
            RecordReference::stays('campaign_conversions', 'source', 'history'),
            RecordReference::stays('automation_runs', 'source', 'history'),
            RecordReference::stays('newsletter_consent_events', 'source', 'history'),
            RecordReference::stays('import_sessions', 'target', 'history'),
            RecordReference::stays('content_locks', 'model', 'who is editing this copy now'),
            RecordReference::stays('editor_scratch_drafts', 'record', 'unsaved typing on this copy'),
            RecordReference::stays('frontend_authoring_field_revisions', 'record', 'left over from the editor on the live page, which is gone'),
            RecordReference::stays('cached_model_urls', 'cacheable', 'cleared by the publish'),
            RecordReference::stays('public_widget_snapshots', 'pageable', 'rebuilt when the page is next shown'),
        ];

        return array_combine(array_map(static fn (RecordReference $reference): string => $reference->name() . ($reference->kind === ReferenceKind::Json ? ':json' : ''), $references), $references);
    }
}
