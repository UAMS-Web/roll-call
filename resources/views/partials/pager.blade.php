@if ($paginator->hasPages())
    <nav class="pager" aria-label="Pages">
        @if ($paginator->onFirstPage())<span class="muted">Previous</span>@else<button class="link" wire:click="previousPage('{{ $paginator->getPageName() }}')">Previous</button>@endif
        <span>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }} ({{ number_format($paginator->total()) }} rows)</span>
        @if ($paginator->hasMorePages())<button class="link" wire:click="nextPage('{{ $paginator->getPageName() }}')">Next</button>@else<span class="muted">Next</span>@endif
    </nav>
@endif
