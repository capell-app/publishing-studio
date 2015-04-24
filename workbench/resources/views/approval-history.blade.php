<x-filament-panels::layout.base>
    <main class="fi-page mx-auto max-w-5xl p-8">
        @livewire(\Capell\PublishingStudio\Livewire\WorkspaceApprovalHistory::class, ['record' => $workspace])
    </main>
</x-filament-panels::layout.base>
