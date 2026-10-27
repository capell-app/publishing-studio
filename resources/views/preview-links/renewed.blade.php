<div data-preview-link-handoff>
    <p>{{ __('capell-publishing-studio::workspace.preview_links.renewed_description') }}</p>
    <p>{{ __('capell-publishing-studio::workspace.preview_links.valid_until') }} <time datetime="{{ $expiresAt }}">{{ $expiresAt }}</time></p>
    <p>{{ __('capell-publishing-studio::workspace.preview_links.copy_url') }}</p>
    <p><a href="{{ $url }}"
        target="_blank"
        rel="noopener noreferrer">{{ $url }}</a></p>
    <a
        href="{{ $url }}"
        target="_blank"
        rel="noopener noreferrer"
        >{{ __('capell-publishing-studio::workspace.preview_links.open') }}</a
    >
</div>
