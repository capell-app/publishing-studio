{{-- The page editor's History drawer, with who sent the page for review and who approved it above the versions. --}}
<div class="space-y-6">
    <section
        class="text-sm text-gray-700 dark:text-gray-200"
        data-approval-history
    >
        <h3 class="font-medium text-gray-950 dark:text-white">
            {{ __('capell-publishing-studio::approvals.history') }}
        </h3>
        <ul class="mt-2 space-y-2">
            @foreach ($approvals as $approval)
                <li class="min-w-0 break-words">
                    {{ $approval['text'] }}
                    @if ($approval['note'] !== null)
                        <p class="mt-1 whitespace-pre-line text-gray-950 dark:text-white">{{ $approval['note'] }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>

    {{ $versions }}
</div>
