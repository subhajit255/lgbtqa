@extends('layout.app')
@section('content')
    <div class="app-main flex-column flex-row-fluid" id="kt_app_main">
        <div class="d-flex flex-column flex-column-fluid">
            <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
                <div id="kt_app_toolbar_container" class="app-container container-xxl d-flex flex-stack">
                    <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                        <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">
                            Event List</h1>
                        <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                            <li class="breadcrumb-item text-muted">
                                <a href="{{ route('admin.dashboard') }}">Dashboard</a>
                            </li>
                            <li class="breadcrumb-item">
                                <span class="bullet bg-gray-400 w-5px h-2px"></span>
                            </li>
                            <li class="breadcrumb-item text-muted">Events</li>
                        </ul>
                    </div>
                    <div class="d-flex align-items-center flex-wrap gap-2 gap-lg-3">
                        <form action="{{ route('admin.event.list') }}" method="GET"
                            class="d-flex align-items-center my-1 gap-2">
                            <div class="position-relative">
                                <i class="fas fa-search position-absolute top-50 translate-middle-y ms-4 text-gray-500"></i>
                                <input type="text" name="keyword" value="{{ request()->get('keyword') }}"
                                    class="form-control form-control-sm form-control-solid ps-12 glass-input"
                                    placeholder="Search Event..." style="width: 240px;">
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary glass-button px-4">
                                <i class="fas fa-search me-1"></i> Search
                            </button>
                            <a href="{{ route('admin.event.list') }}" class="btn btn-sm btn-secondary glass-button px-4">
                                <i class="fas fa-sync-alt me-1"></i> Reset
                            </a>
                        </form>
                        <button type="button" id="syncEventfrogBtn" class="btn btn-sm btn-light-primary">
                            <i class="fas fa-cloud-download-alt me-1"></i> Sync Eventfrog
                        </button>
                        <div class="d-flex justify-content-end">
                            <button type="button" class="btn btn-sm btn-dark goTo"
                                data-action="{{ route('admin.event.add') }}">
                                <i class="fas fa-plus me-1"></i> Add New Event
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <div id="kt_app_content" class="app-content flex-column-fluid">
                <div id="kt_app_content_container" class="app-container container-xxl">
                    <div class="card">
                        <div class="card-body table-responsive">
                            <table class="table align-middle table-row-dashed fs-6 gy-5" id="kt_events_table">
                                <thead>
                                    <tr class="text-start text-gray-400 fw-bold fs-7 text-uppercase gs-0">
                                        <th class="min-w-50px">Sl No</th>
                                        <th class="min-w-200px">Event</th>
                                        <th class="min-w-150px">Date & Time</th>
                                        <th class="min-w-120px">Location</th>
                                        <th class="min-w-150px">Host Details</th>
                                        <th class="min-w-120px">Audience / Tags</th>
                                        <th class="min-w-100px">Status</th>
                                        <th class="text-end min-w-100px">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="fw-semibold text-gray-600">
                                    @forelse ($details as $detail)
                                        <tr>
                                            <td>{{ $details->firstItem() + $loop->index }}</td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <div class="symbol symbol-50px me-3">
                                                        <img src="{{ $detail->image_path }}" alt="Event Banner" style="object-fit: cover; width: 50px; height: 50px; border-radius: 8px;">
                                                    </div>
                                                    <div class="d-flex flex-column">
                                                        <span class="text-gray-800 fw-bold fs-6">
                                                            {{ $detail->title }}
                                                            @if($detail->source_attribution === 'Eventfrog' || $detail->external_source === 'eventfrog')
                                                                <span class="badge badge-light-success fs-9 ms-1">Eventfrog</span>
                                                            @endif
                                                        </span>
                                                        @if($detail->description)
                                                            <span class="text-muted fs-7">{{ Str::limit($detail->description, 50) }}</span>
                                                        @endif
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="d-flex flex-column">
                                                    <span class="text-gray-800 fw-semibold">{{ Carbon\Carbon::parse($detail->event_date)->format('M d, Y') }}</span>
                                                    <span class="text-muted fs-7">
                                                        @if(!empty($detail->is_all_day))
                                                            All Day
                                                        @else
                                                            {{ $detail->start_time }}{{ $detail->end_time ? ' - ' . $detail->end_time : '' }}
                                                        @endif
                                                    </span>
                                                </div>
                                            </td>
                                            <td>{{ $detail->location }}</td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <div class="symbol symbol-35px symbol-circle me-3">
                                                        <img src="{{ $detail->host_image_path }}" alt="Host Avatar" style="object-fit: cover;">
                                                    </div>
                                                    <div class="d-flex flex-column">
                                                        <span class="text-gray-800 fw-bold fs-7">{{ $detail->host_name }}</span>
                                                        <span class="text-muted fs-8">{{ $detail->host_type }} {{ $detail->host_pronouns ? '('.$detail->host_pronouns.')' : '' }}</span>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="d-flex flex-column gap-1">
                                                    @if($detail->audience)
                                                        <span class="badge badge-light-primary fs-8 fw-bold align-self-start">{{ $detail->audience }}</span>
                                                    @endif
                                                    @if($detail->tags)
                                                        <div class="d-flex flex-wrap gap-1">
                                                            @foreach(explode(',', $detail->tags) as $tag)
                                                                <span class="badge badge-light-secondary fs-9 fw-semibold">{{ trim($tag) }}</span>
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                </div>
                                            </td>
                                            <td>
                                                <div class="form-check form-switch">
                                                    <input type="checkbox" data-uuid="{{ $detail->uuid }}"
                                                        data-table="events" class="form-check-input isVerified"
                                                        id="status_{{ $detail->id }}"
                                                        value="{{ $detail->is_active ?? 0 }}" {{ $detail->is_active == 1 ? 'checked' : '' }}>
                                                    <label class="custom-control-label fs-7"
                                                        for="status_{{ $detail->id }}">{{ $detail->is_active == 1 ? 'Active' : 'Inactive' }}</label>
                                                </div>
                                            </td>
                                            <td class="text-end">
                                                <a href="javascript:void(0)"
                                                    class="btn btn-sm btn-light btn-active-light-primary"
                                                    data-kt-menu-trigger="click"
                                                    data-kt-menu-placement="bottom-end">Actions</a>
                                                <div class="menu menu-sub menu-sub-dropdown menu-column menu-rounded menu-gray-600 menu-state-bg-light-primary fw-semibold fs-7 w-125px py-4"
                                                    data-kt-menu="true">
                                                    <div class="menu-item px-3">
                                                        <a class="menu-link px-3"
                                                            href="{{ route('admin.event.add', $detail->uuid) }}">Edit</a>
                                                    </div>
                                                    <div class="menu-item px-3">
                                                        <a href="javascript:void(0)" data-table="events"
                                                            data-uuid="{{ $detail->uuid }}"
                                                            class="menu-link px-3 deleteData text-danger">Delete</a>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="8">
                                                @include('partials.empty_state', [
                                                    'title' => 'No Events Found',
                                                    'description' => "We couldn't find any events matching your criteria. Try resetting your search or syncing from Eventfrog.",
                                                    'action_url' => route('admin.event.add'),
                                                    'action_text' => 'Add New Event',
                                                    'action_icon' => 'fas fa-plus',
                                                ])
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                            {!! $details->withQueryString()->links('pagination::bootstrap-5') !!}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="eventfrogSyncLoader"
        style="display: none; position: fixed; inset: 0; background: rgba(0, 0, 0, 0.55); z-index: 9999; align-items: center; justify-content: center;">
        <div class="card shadow-lg p-6 text-center" style="min-width: 340px; border-radius: 12px;">
            <div class="d-flex flex-column align-items-center gap-3">
                <div class="spinner-border text-primary" role="status" style="width: 3rem; height: 3rem;">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <div class="fw-bold fs-5 text-gray-800">Syncing Eventfrog Events...</div>
                <div id="eventfrogSyncProgress" class="text-muted fs-7">Please wait while events are being fetched.</div>
                <button type="button" id="stopEventfrogSyncBtn" class="btn btn-sm btn-light-danger mt-2">
                    Stop &amp; Reload
                </button>
            </div>
        </div>
    </div>
@endsection

@push('script')
<script>
    document.getElementById('syncEventfrogBtn')?.addEventListener('click', async function () {
        const btn = this;
        const loader = document.getElementById('eventfrogSyncLoader');
        const progressEl = document.getElementById('eventfrogSyncProgress');
        const stopBtn = document.getElementById('stopEventfrogSyncBtn');
        const originalText = btn.innerHTML;

        let stopRequested = false;
        if (stopBtn) {
            stopBtn.disabled = false;
            stopBtn.textContent = 'Stop & Reload';
            stopBtn.onclick = function () {
                stopRequested = true;
                stopBtn.disabled = true;
                stopBtn.textContent = 'Stopping after current batch...';
            };
        }

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Syncing...';
        if (loader) {
            loader.style.display = 'flex';
        }

        let totalFetched = 0;
        let hasMore = true;

        try {
            while (hasMore && !stopRequested) {
                const res = await fetch("{{ route('admin.event.sync-eventfrog') }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ per_page: 100, max_pages: 1 })
                });

                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.status) {
                    throw new Error(data.message || 'Failed to sync Eventfrog events.');
                }

                const stats = data.data || {};
                totalFetched += Number(stats.fetched || 0);
                hasMore = Boolean(stats.has_more);

                if (progressEl) {
                    const totalSuffix = stats.total ? ` of ${stats.total}` : '';
                    progressEl.textContent = `Fetched ${totalFetched}${totalSuffix} events (page ${stats.start_page || 1})...`;
                }
            }

            window.location.reload();
        } catch (err) {
            if (loader) {
                loader.style.display = 'none';
            }
            btn.disabled = false;
            btn.innerHTML = originalText;
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'error',
                    title: 'Sync Failed',
                    text: err.message || 'Failed to sync Eventfrog events.'
                });
            } else {
                alert(err.message || 'Failed to sync Eventfrog events.');
            }
        }
    });
</script>
@endpush
