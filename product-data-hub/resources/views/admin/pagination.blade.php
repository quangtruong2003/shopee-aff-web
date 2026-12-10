@if($paginator->hasPages())
    <nav class="pagination" aria-label="Phân trang">
        @if($paginator->previousPageUrl()) <a class="button secondary" href="{{ $paginator->previousPageUrl() }}">Trang trước</a> @endif
        <span>Trang {{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
        @if($paginator->nextPageUrl()) <a class="button secondary" href="{{ $paginator->nextPageUrl() }}">Trang sau</a> @endif
    </nav>
@endif
