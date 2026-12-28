@php
    use Capell\Admin\Data\Activity\ActivityFieldDiffData;
    use Capell\Admin\Data\Activity\ActivityChangeSetData;
    use Capell\PublishingStudio\Filament\Resources\Pages\Pages\PageVersionHistoryPage;
    use Capell\PublishingStudio\Models\PublishingRevision;
    use Illuminate\Support\Collection;

    /** @var Collection<int, PublishingRevision> $revisions */
    /** @var list<ActivityFieldDiffData> $fieldDiffs */
    /** @var ActivityChangeSetData|null $changeSet */
    /** @var PublishingRevision|null $selectedRevision */
    /** @var PageVersionHistoryPage $this */

    $statusLabels = [
        'created' => __('capell-publishing-studio::workspace.revisions.status_created'),
        'updated' => __('capell-publishing-studio::workspace.revisions.status_updated'),
        'deleted' => __('capell-publishing-studio::workspace.revisions.status_deleted'),
    ];
@endphp

<x-filament-panels::page>
    <div class="flex items-start gap-6">
        {{-- Main diff area --}}
        <div class="min-w-0 flex-1 space-y-4">
            @if ($selectedRevision === null)
                <x-filament::section>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __('capell-publishing-studio::workspace.revisions.select_prompt') }}
                    </p>
                </x-filament::section>
            @elseif ($fieldDiffs === [])
                <x-filament::section>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __('capell-admin::workspace.compare.empty') }}
                    </p>
                </x-filament::section>
            @else
                <div class="space-y-4">
                    <x-filament::section
                        :heading="__('capell-publishing-studio::workspace.revisions.changes')"
                        :description="$changeSet?->summary"
                    >
                        <div
                            class="divide-y divide-gray-100 dark:divide-gray-800"
                        >
                            @foreach ($fieldDiffs as $field)
                                <div class="py-4 first:pt-0 last:pb-0">
                                    <div
                                        class="flex items-center justify-between gap-3"
                                    >
                                        <h3
                                            class="font-medium text-gray-900 dark:text-white"
                                        >
                                            {{ $field->label }}
                                        </h3>
                                        <span
                                            class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300"
                                        >
                                            {{ $statusLabels[$field->status] ?? $field->status }}
                                        </span>
                                    </div>

                                    <div class="mt-2 grid gap-3 md:grid-cols-2">
                                        <div
                                            class="rounded-lg border border-red-200 bg-red-50 p-3 dark:border-red-900/50 dark:bg-red-950/20"
                                        >
                                            <p class="text-xs font-medium uppercase tracking-wide text-red-700 dark:text-red-300">
                                                {{ __('capell-publishing-studio::workspace.revisions.current_value') }}
                                            </p>
                                            <p class="mt-1 whitespace-pre-wrap text-sm text-gray-800 dark:text-gray-100">
                                                {{ $field->beforeSummary }}
                                            </p>
                                        </div>
                                        <div
                                            class="rounded-lg border border-green-200 bg-green-50 p-3 dark:border-green-900/50 dark:bg-green-950/20"
                                        >
                                            <p class="text-xs font-medium uppercase tracking-wide text-green-700 dark:text-green-300">
                                                {{ __('capell-publishing-studio::workspace.revisions.restored_value') }}
                                            </p>
                                            <p class="mt-1 whitespace-pre-wrap text-sm text-gray-800 dark:text-gray-100">
                                                {{ $field->afterSummary }}
                                            </p>
                                        </div>
                                    </div>

                                    @if ($field->nestedChanges !== [])
                                        <div
                                            class="mt-3 overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700"
                                        >
                                            <p class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-300">
                                                {{ __('capell-publishing-studio::workspace.revisions.nested_change') }}
                                            </p>
                                            <div
                                                class="divide-y divide-gray-100 dark:divide-gray-800"
                                            >
                                                @foreach ($field->nestedChanges as $nestedChange)
                                                    <div
                                                        class="grid gap-2 px-3 py-2 text-sm md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)]"
                                                    >
                                                        <span
                                                            class="font-medium text-gray-700 dark:text-gray-200"
                                                            >{{ $nestedChange->label }}</span
                                                        >
                                                        <span
                                                            class="text-red-700 dark:text-red-300"
                                                            >{{ $nestedChange->beforeSummary }}</span
                                                        >
                                                        <span
                                                            class="text-green-700 dark:text-green-300"
                                                            >{{ $nestedChange->afterSummary }}</span
                                                        >
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endif

                                    <details
                                        class="mt-3 text-xs text-gray-500 dark:text-gray-400"
                                    >
                                        <summary
                                            class="cursor-pointer select-none"
                                        >
                                            {{ __('capell-publishing-studio::workspace.revisions.raw_details') }}
                                        </summary>
                                        <div
                                            class="mt-2 grid gap-3 md:grid-cols-2"
                                        >
                                            <pre
                                                class="overflow-auto rounded bg-gray-50 p-3 dark:bg-gray-900"
                                                >{{ $field->beforeDetail }}</pre
                                            >
                                            <pre
                                                class="overflow-auto rounded bg-gray-50 p-3 dark:bg-gray-900"
                                                >{{ $field->afterDetail }}</pre
                                            >
                                        </div>
                                    </details>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                </div>
            @endif
        </div>

        {{-- Version timeline sidebar --}}
        <div class="w-72 shrink-0">
            <div
                class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900"
            >
                <div
                    class="border-b border-gray-200 px-4 py-3 dark:border-gray-700"
                >
                    <h3
                        class="text-sm font-semibold text-gray-900 dark:text-white"
                    >
                        {{ __('capell-admin::button.version_history') }}
                    </h3>
                </div>

                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                    {{-- Current live version --}}
                    <div class="flex items-start gap-3 px-4 py-3">
                        <div
                            class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center"
                        >
                            <div
                                class="h-2.5 w-2.5 rounded-full bg-green-500"
                            ></div>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                {{ __('capell-admin::message.version_history_current') }}
                            </p>
                            @if ($this->record->updated_at)
                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $this->record->updated_at->locale(app()->getLocale())->isoFormat('LLL') }}
                                </p>
                            @endif
                        </div>
                    </div>

                    {{-- Published entity revisions --}}
                    @forelse ($revisions as $revision)
                        @php
                            $isSelected = $this->selectedRevisionId === (int) $revision->getKey();
                            $actorName = $revision->actor?->getAttribute('name');
                            $workspaceName = $revision->workspace?->name;
                        @endphp

                        <button
                            type="button"
                            wire:click="selectRevision({{ $revision->getKey() }})"
                            class="{{ $isSelected ? 'bg-primary-50 dark:bg-primary-900/20' : '' }} flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-gray-50 dark:hover:bg-gray-800"
                        >
                            <div
                                class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center"
                            >
                                <div
                                    class="{{ $isSelected ? 'bg-primary-600' : 'border-2 border-gray-300 dark:border-gray-600' }} h-2.5 w-2.5 rounded-full"
                                ></div>
                            </div>
                            <div class="min-w-0 flex-1 space-y-1">
                                <p
                                    class="{{ $isSelected ? 'text-primary-700 dark:text-primary-300' : 'text-gray-900 dark:text-white' }} truncate text-sm font-medium"
                                >
                                    {{ __('capell-publishing-studio::workspace.revisions.version_label', ['version' => $revision->version]) }}
                                </p>
                                @if ($revision->created_at)
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $revision->created_at->locale(app()->getLocale())->isoFormat('LLL') }}
                                    </p>
                                @endif

                                @if ($workspaceName)
                                    <p class="text-xs text-gray-400 dark:text-gray-500">{{ $workspaceName }}</p>
                                @endif

                                @if ($actorName)
                                    <p class="text-xs text-gray-400 dark:text-gray-500">{{ $actorName }}</p>
                                @endif

                                <span
                                    class="{{
                                        match ($revision->event_type->value) {
                                            'published' => 'bg-green-50 text-green-700 dark:bg-green-900/30 dark:text-green-300',
                                            'restored' => 'bg-yellow-50 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-300',
                                            default => 'bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-400',
                                        }
                                    }} inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                                >
                                    {{ $revision->event_type->value }}
                                </span>
                            </div>
                        </button>
                    @empty
                        <div class="px-4 py-6 text-center">
                            <p class="text-sm text-gray-400 dark:text-gray-500">
                                {{ __('capell-publishing-studio::workspace.revisions.empty') }}
                            </p>
                        </div>
                    @endforelse
                </div>

                {{-- Selected revision metadata --}}
                @if ($selectedRevision !== null)
                    <div
                        class="space-y-2 border-t border-gray-200 p-3 dark:border-gray-700"
                    >
                        @if ($selectedRevision->publishedVersion)
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                {{ $selectedRevision->publishedVersion->name }}
                            </p>
                        @endif

                        @if ($selectedRevision->notes)
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $selectedRevision->notes }}</p>
                        @endif

                        @if ($notice = $this->siteRefusal() ?? $this->firstReleaseNotice())
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ $notice }}
                            </p>
                        @endif

                        @if ($this->canRollbackSelectedRelease())
                            <x-filament::button
                                color="warning"
                                icon="heroicon-o-arrow-uturn-left"
                                wire:click="mountAction('rollbackRelease')"
                            >
                                {{ __('capell-publishing-studio::workspace.revisions.rollback_release_action') }}
                            </x-filament::button>
                        @endif

                        @if ($this->canUndoSelectedRelease())
                            <x-filament::button
                                color="warning"
                                icon="heroicon-o-arrow-uturn-left"
                                wire:click="mountAction('undoRelease')"
                            >
                                {{ __('capell-publishing-studio::workspace.revisions.undo_release_action') }}
                            </x-filament::button>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
