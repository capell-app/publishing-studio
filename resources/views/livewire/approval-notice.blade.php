<x-filament-widgets::widget>
    @if ($request !== null)
        <section
            class="rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
            data-approval-notice="{{ $request->wasSentBack() ? 'back' : 'waiting' }}"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="min-w-0 font-medium text-gray-950 dark:text-white">
                    @if ($request->wasSentBack())
                        {{ __('capell-publishing-studio::approvals.notice_back', ['name' => $name, 'time' => $request->sent_back_at?->diffForHumans()]) }}
                    @elseif ($isOwn)
                        {{ __('capell-publishing-studio::approvals.notice_own', ['time' => $request->requested_at->diffForHumans()]) }}
                    @elseif (! $mayDecide)
                        {{ __('capell-publishing-studio::approvals.notice_colleague', ['name' => $name, 'time' => $request->requested_at->diffForHumans()]) }}
                    @else
                        {{ __('capell-publishing-studio::approvals.notice_waiting', ['name' => $name, 'time' => $request->requested_at->diffForHumans()]) }}
                    @endif
                    @if ($changedBy !== null)
                        {{ __('capell-publishing-studio::approvals.notice_changed', ['name' => $changedBy]) }}
                    @endif
                </p>

                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    @if ($liveUrl)
                        <x-filament::link
                            :href="$liveUrl"
                            target="_blank"
                            rel="noopener"
                            color="gray"
                        >
                            {{ __('capell-admin::page_saving.see_live') }}
                        </x-filament::link>
                    @endif

                    @if ($mayDiscard)
                        {{-- The page form this stands above asks first, and discards. --}}
                        <x-filament::link
                            tag="button"
                            type="button"
                            color="danger"
                            wire:click="$parent.mountAction('discardPageDraft')"
                        >
                            {{ __('capell-admin::page_saving.discard') }}
                        </x-filament::link>
                    @endif

                    @if ($mayDecide)
                        {{ $this->sendBackAction }}
                    @endif
                </div>
            </div>

            @if ($request->wasSentBack())
                <p class="mt-2 break-words whitespace-pre-line">{{ $request->note }}</p>
            @endif

            @if ($changes !== [])
                <dl class="mt-3 space-y-3">
                    @foreach ($changes as $change)
                        <div>
                            <dt class="font-medium">{{ $change->name }}</dt>
                            @if ($change->before !== null && $change->before !== '')
                                <dd class="break-words">
                                    <span class="sr-only">
                                        {{ __('capell-publishing-studio::approvals.before') }}
                                    </span>
                                    <del
                                        class="text-danger-700 dark:text-danger-400"
                                        >{{ $change->before }}</del
                                    >
                                </dd>
                            @endif
                            @if ($change->after !== null && $change->after !== '')
                                <dd class="break-words">
                                    <span class="sr-only">
                                        {{ __('capell-publishing-studio::approvals.after') }}
                                    </span>
                                    <ins
                                        class="text-success-700 dark:text-success-400 no-underline"
                                        >{{ $change->after }}</ins
                                    >
                                </dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
            @endif
        </section>

        <x-filament-actions::modals />
    @endif
</x-filament-widgets::widget>
