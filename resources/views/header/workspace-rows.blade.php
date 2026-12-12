@php
    use Filament\Support\Icons\Heroicon;

    /**
     * @var \Capell\PublishingStudio\Models\Workspace|null $current
     * @var \Illuminate\Database\Eloquent\Collection<int, \Capell\PublishingStudio\Models\Workspace> $workspaces
     * @var string|null $manageUrl
     */
@endphp

{{-- Published site and the open workspaces, as rows of the admin header's Tools menu. --}}
<div
    role="group"
    aria-label="{{ __('capell-admin::workspace.switcher.header') }}"
    data-capell-publishing-studio-workspaces
>
    @if ($current === null)
        <x-filament::dropdown.list.item
            :icon="Heroicon::Check"
            disabled
            aria-current="true"
            title="{{ __('capell-admin::workspace.switcher.live_description') }}"
            data-capell-published-site-row
        >
            {{ __('capell-admin::workspace.switcher.live') }}
        </x-filament::dropdown.list.item>
    @else
        <x-filament::dropdown.list.item
            :icon="Heroicon::OutlinedGlobeAlt"
            x-on:click="close(); $dispatch('capell-publishing-studio-return-to-live')"
            title="{{ __('capell-admin::workspace.switcher.live_description') }}"
            data-capell-published-site-row
        >
            {{ __('capell-admin::workspace.switcher.live') }}
        </x-filament::dropdown.list.item>
    @endif

    @foreach ($workspaces as $workspace)
        @if ($current?->id === $workspace->id)
            <x-filament::dropdown.list.item
                :icon="Heroicon::Check"
                disabled
                aria-current="true"
                :data-capell-workspace-row="$workspace->id"
            >
                {{ $workspace->name }}
            </x-filament::dropdown.list.item>
        @else
            <x-filament::dropdown.list.item
                :icon="Heroicon::OutlinedRectangleStack"
                x-on:click="close(); $dispatch('capell-publishing-studio-switch-workspace', { workspaceId: {{ (int) $workspace->id }} })"
                :data-capell-workspace-row="$workspace->id"
            >
                <span class="inline-flex items-center gap-2">
                    @if ($workspace->color !== null)
                        <span
                            class="inline-block h-2.5 w-2.5 flex-shrink-0 rounded-full"
                            @style(['background-color: ' . $workspace->color])
                        ></span>
                    @endif
                    {{ $workspace->name }}
                </span>
            </x-filament::dropdown.list.item>
        @endif
    @endforeach

    @if ($manageUrl !== null)
        <x-filament::dropdown.list.item
            tag="a"
            :href="$manageUrl"
            :icon="Heroicon::OutlinedPlusCircle"
            data-capell-manage-workspaces-row
        >
            {{ __('capell-admin::workspace.switcher.manage') }}
        </x-filament::dropdown.list.item>
    @endif
</div>
