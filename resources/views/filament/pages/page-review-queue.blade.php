<x-filament-panels::page>
    {{ $this->table }}

    @if ($records !== [])
        <x-filament::section
            :heading="__('capell-publishing-studio::review.queue.other_title')"
        >
            <x-slot name="description">
                {{ __('capell-publishing-studio::review.queue.other_description') }}
            </x-slot>

            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($records as $record)
                    <li class="py-3 text-sm">
                        <a
                            href="{{ $record['url'] }}"
                            class="font-medium hover:underline"
                            >{{ $record['title'] }}</a
                        >
                        <p class="text-gray-600 dark:text-gray-400">{{ $record['about'] }}</p>
                        @if ($record['submitted'] !== null)
                            <p class="text-gray-600 dark:text-gray-400">{{ __('capell-publishing-studio::review.queue.submitted_at') }} {{ $record['submitted'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</x-filament-panels::page>
