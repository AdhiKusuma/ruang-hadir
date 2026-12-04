@if ($paginator->hasPages())
    @php
        $currentPage = $paginator->currentPage();
        $lastPage = $paginator->lastPage();
        $labelCount = min(5, $lastPage);
        $labelStart = $lastPage <= $labelCount
            ? 1
            : min(max(1, $currentPage - intdiv($labelCount, 2)), $lastPage - $labelCount + 1);
        $labelEnd = min($lastPage, $labelStart + $labelCount - 1);
        $progress = $lastPage > 1 ? (($currentPage - 1) / ($lastPage - 1)) * 100 : 0;
    @endphp

    <nav class="pagination-nav pagination-slider" data-pagination-slider data-page-name="{{ $paginator->getPageName() }}" role="navigation" aria-label="Navigasi halaman">
        <p class="pagination-count">Menampilkan {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} dari {{ number_format($paginator->total(), 0, ',', '.') }} baris</p>
        <div class="pagination-slider-labels">
            @for ($page = $labelStart; $page <= $labelEnd; $page++)
                @php($distance = abs($page - $currentPage))
                <a class="{{ $page === $currentPage ? 'is-current' : 'is-distance-' . min(4, max(1, $distance)) }}" href="{{ $paginator->url($page) }}">{{ $page }}</a>
            @endfor
        </div>

        <div class="pagination-slider-control">
            <input
                class="pagination-range"
                type="range"
                min="1"
                max="{{ $lastPage }}"
                step="1"
                value="{{ $currentPage }}"
                style="--pagination-progress: {{ $progress }}%;"
                aria-label="Pilih halaman"
                aria-valuemin="1"
                aria-valuemax="{{ $lastPage }}"
                aria-valuenow="{{ $currentPage }}"
            >
        </div>
    </nav>
@endif

@once
    <script>
        if (!window.__ruangHadirPaginationSlider) {
            window.__ruangHadirPaginationSlider = true;
            const syncPaginationLabels = (range) => {
                const pagination = range.closest('[data-pagination-slider]');
                if (!pagination) return;
                const pageName = pagination.dataset.pageName || 'page';
                const currentPage = Number(range.value) || 1;

                pagination.querySelectorAll('.pagination-slider-labels a').forEach((label) => {
                    const labelPage = Number(new URL(label.href, window.location.href).searchParams.get(pageName));
                    const distance = Math.min(4, Math.max(1, Math.abs(labelPage - currentPage)));
                    label.classList.toggle('is-current', labelPage === currentPage);
                    label.classList.remove('is-distance-1', 'is-distance-2', 'is-distance-3', 'is-distance-4');
                    if (labelPage !== currentPage) label.classList.add(`is-distance-${distance}`);
                });
            };

            document.addEventListener('input', (event) => {
                const range = event.target.closest?.('.pagination-range');
                if (!range) return;
                const minimum = Number(range.min) || 1;
                const maximum = Number(range.max) || minimum;
                const value = Number(range.value) || minimum;
                const progress = maximum > minimum ? ((value - minimum) / (maximum - minimum)) * 100 : 0;
                range.style.setProperty('--pagination-progress', `${progress}%`);
                range.setAttribute('aria-valuenow', String(value));
                syncPaginationLabels(range);
            });

            document.addEventListener('change', (event) => {
                const range = event.target.closest?.('.pagination-range');
                if (!range) return;
                const pagination = range.closest('[data-pagination-slider]');
                if (!pagination) return;
                syncPaginationLabels(range);
                const url = new URL(window.location.href);
                url.searchParams.set(pagination.dataset.pageName || 'page', range.value);
                window.location.assign(url.toString());
            });
        }
    </script>
@endonce
