@extends('layout.app')
@section('content')
    <style>
        .post-feed-card {
            border-radius: 16px;
            background: #ffffff;
            border: 1px solid #eef2f6 !important;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
            transition: transform 0.22s ease, box-shadow 0.22s ease;
            height: 420px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .post-feed-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.1);
        }

        .post-feed-card .card-header {
            padding: 16px 18px 10px;
            border-bottom: 0;
            background: transparent;
            flex-shrink: 0;
        }

        .post-feed-avatar {
            width: 40px;
            height: 40px;
            object-fit: cover;
            border-radius: 50%;
            border: 2px solid #e2e8f0;
            background: #f1f5f9;
        }

        .post-feed-body {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
            padding: 0;
        }

        .post-feed-text {
            padding: 4px 18px 12px;
            flex-shrink: 0;
        }

        .post-feed-title {
            font-size: 0.96rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 4px;
            display: -webkit-box;
            -webkit-line-clamp: 1;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .post-feed-description {
            font-size: 0.84rem;
            color: #64748b;
            line-height: 1.45;
            min-height: 2.45em;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .post-media-box {
            height: 215px;
            width: 100%;
            margin-top: auto;
            padding: 0 12px;
            overflow: hidden;
            flex-shrink: 0;
        }

        .post-media-item {
            position: relative;
            display: block;
            width: 100%;
            overflow: hidden;
            border-radius: 10px;
            background: #f1f5f9;
            cursor: pointer;
        }

        .post-media-item img,
        .post-media-item video {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform 0.25s ease;
        }

        .post-media-item:hover img {
            transform: scale(1.04);
        }

        .post-media-zoom-hint {
            position: absolute;
            inset: 0;
            background: rgba(15, 23, 42, 0.28);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            opacity: 0;
            transition: opacity 0.2s ease;
            pointer-events: none;
        }

        .post-media-item:hover .post-media-zoom-hint {
            opacity: 1;
        }

        .post-text-placeholder {
            height: 215px;
            margin: auto 12px 0;
            border-radius: 12px;
            background: linear-gradient(135deg, #f8fafc 0%, #eef2ff 100%);
            border: 1px dashed #cbd5e1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 20px;
            color: #64748b;
            flex-shrink: 0;
        }

        .post-text-placeholder p {
            margin: 8px 0 0;
            font-size: 0.85rem;
            color: #475569;
            display: -webkit-box;
            -webkit-line-clamp: 4;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .post-feed-card .card-footer {
            padding: 12px 18px;
            border-top: 1px solid #f1f5f9;
            background: #ffffff;
            margin-top: 12px;
            flex-shrink: 0;
        }

        .post-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 600;
        }

        .post-status-pill.is-active {
            background: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
        }

        .post-status-pill.is-inactive {
            background: #fffbeb;
            color: #b45309;
            border: 1px solid #fcd34d;
        }

        .post-feed-card .form-check-input.isVerified {
            cursor: pointer;
            width: 2.35em;
            height: 1.25em;
        }

        .post-feed-card .form-check-input.isVerified:checked {
            background-color: #7c3aed;
            border-color: #7c3aed;
        }

        .post-preview-img {
            max-height: 75vh;
            max-width: 100%;
            object-fit: contain;
            border-radius: 10px;
        }
    </style>

    <div class="app-main flex-column flex-row-fluid" id="kt_app_main">
        <div class="d-flex flex-column flex-column-fluid">
            <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
                <div id="kt_app_toolbar_container" class="app-container container-xxl d-flex flex-stack flex-wrap gap-3">
                    <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                        <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">
                            Post Feed
                        </h1>
                        <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                            <li class="breadcrumb-item text-muted">
                                <a href="{{ route('admin.dashboard') }}" class="text-muted text-hover-primary">Dashboard</a>
                            </li>
                            <li class="breadcrumb-item">
                                <span class="bullet bg-gray-400 w-5px h-2px"></span>
                            </li>
                            <li class="breadcrumb-item text-dark">Posts</li>
                        </ul>
                    </div>
                    <div class="d-flex align-items-center gap-2 gap-lg-3">
                        <button type="button" class="btn btn-primary btn-sm goTo px-4"
                            data-action="{{ route('admin.post.add') }}">
                            <i class="bi bi-plus-lg fs-5 me-1"></i> Create New Post
                        </button>
                    </div>
                </div>
            </div>

            <div id="kt_app_content" class="app-content flex-column-fluid">
                <div id="kt_app_content_container" class="app-container container-xxl">
                    <div class="row g-6">
                        @forelse ($details as $detail)
                            <div class="col-md-6 col-xl-4">
                                <div class="card post-feed-card">
                                    <div class="card-header d-flex align-items-center justify-content-between">
                                        <div class="d-flex align-items-center gap-3 min-w-0">
                                            @if ($detail->user)
                                                <img src="{{ $detail->user->image_path }}"
                                                    alt="{{ $detail->user->name }}"
                                                    width="40" height="40"
                                                    onerror="this.onerror=null;this.src='{{ asset('assets/media/avatars/blank.png') }}';"
                                                    class="post-feed-avatar flex-shrink-0">
                                            @else
                                                <div class="post-feed-avatar flex-shrink-0 d-flex align-items-center justify-content-center bg-light-primary text-primary fw-bold fs-6">
                                                    A
                                                </div>
                                            @endif
                                            <div class="d-flex flex-column min-w-0">
                                                <a href="{{ route('admin.post.view', $detail->uuid) }}"
                                                    class="fs-6 fw-bold text-gray-900 text-hover-primary text-truncate lh-sm">
                                                    {{ $detail->user->name ?? 'Admin' }}
                                                </a>
                                                <span class="text-muted fw-medium fs-8">
                                                    <i class="far fa-clock me-1"></i>{{ $detail->created_at->diffForHumans() }}
                                                </span>
                                            </div>
                                        </div>

                                        <div class="card-toolbar flex-shrink-0">
                                            <button type="button"
                                                class="btn btn-clean btn-sm btn-icon btn-active-light-primary"
                                                data-kt-menu-trigger="click" data-kt-menu-placement="bottom-end">
                                                <i class="bi bi-three-dots-vertical fs-4 text-gray-600"></i>
                                            </button>
                                            <div class="menu menu-sub menu-sub-dropdown menu-column menu-rounded menu-gray-800 menu-state-bg-light-primary fw-semibold w-160px py-2 shadow-sm border"
                                                data-kt-menu="true">
                                                <div class="menu-item px-2">
                                                    <a href="{{ route('admin.post.view', $detail->uuid) }}"
                                                        class="menu-link px-3 rounded-2">
                                                        <i class="bi bi-eye me-2 text-primary"></i> View Details
                                                    </a>
                                                </div>
                                                <div class="menu-item px-2">
                                                    <a href="{{ route('admin.post.add', $detail->uuid) }}"
                                                        class="menu-link px-3 rounded-2">
                                                        <i class="bi bi-pencil me-2 text-info"></i> Edit Post
                                                    </a>
                                                </div>
                                                <div class="menu-item px-2">
                                                    <a href="{{ route('admin.post.engagements.list', $detail->uuid) }}"
                                                        class="menu-link px-3 rounded-2">
                                                        <i class="bi bi-chat-right-text me-2 text-success"></i> Engagements
                                                    </a>
                                                </div>
                                                <div class="menu-item px-2">
                                                    <a href="javascript:void(0)" data-table="posts"
                                                        data-uuid="{{ $detail->uuid }}"
                                                        class="menu-link px-3 rounded-2 deleteData text-danger">
                                                        <i class="bi bi-trash me-2 text-danger"></i> Delete Post
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="card-body post-feed-body">
                                        <div class="post-feed-text">
                                            <h4 class="post-feed-title" title="{{ $detail->title }}">{{ $detail->title }}</h4>
                                            <div class="post-feed-description">
                                                {{ Str::limit(strip_tags($detail->description), 120) ?: 'No description provided.' }}
                                            </div>
                                        </div>

                                        @if ($detail->media->count() > 0)
                                            @php $mediaCount = $detail->media->count(); @endphp
                                            <div class="post-media-box">
                                                <div class="row g-1 h-100">
                                                    @foreach ($detail->media->take(4) as $index => $media)
                                                        @php
                                                            if ($mediaCount == 1) {
                                                                $colClass = 'col-12';
                                                                $itemHeight = '215px';
                                                            } elseif ($mediaCount == 2) {
                                                                $colClass = 'col-6';
                                                                $itemHeight = '215px';
                                                            } elseif ($index == 0) {
                                                                $colClass = 'col-12';
                                                                $itemHeight = '126px';
                                                            } else {
                                                                $colClass = $mediaCount == 3 ? 'col-6' : 'col-4';
                                                                $itemHeight = '85px';
                                                            }
                                                        @endphp
                                                        <div class="{{ $colClass }}">
                                                            @if ($media->file_type == 'image')
                                                                <a href="javascript:void(0)"
                                                                    class="post-media-item post-image-preview-trigger"
                                                                    style="height: {{ $itemHeight }};"
                                                                    data-src="{{ $media->file_path }}"
                                                                    data-title="{{ $detail->title }}"
                                                                    data-author="{{ $detail->user->name ?? 'Admin' }}">
                                                                    <img src="{{ $media->file_path }}"
                                                                        alt="{{ $detail->title }}"
                                                                        style="width: 100%; height: {{ $itemHeight }}; object-fit: cover;">
                                                                    <span class="post-media-zoom-hint">
                                                                        <i class="bi bi-arrows-fullscreen fs-4"></i>
                                                                    </span>
                                                                    @if ($index == 3 && $mediaCount > 4)
                                                                        <div class="position-absolute top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center"
                                                                            style="background: rgba(15, 23, 42, 0.58);">
                                                                            <span class="text-white fw-bold fs-2">+{{ $mediaCount - 4 }}</span>
                                                                        </div>
                                                                    @endif
                                                                </a>
                                                            @else
                                                                <div class="post-media-item bg-black" style="height: {{ $itemHeight }};">
                                                                    <video controls preload="metadata" playsinline
                                                                        style="width: 100%; height: {{ $itemHeight }}; object-fit: cover; background: #000;">
                                                                        <source src="{{ $media->file_path }}">
                                                                    </video>
                                                                </div>
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @else
                                            <div class="post-text-placeholder">
                                                <i class="bi bi-chat-square-quote fs-2 text-primary opacity-50"></i>
                                                <p>{{ Str::limit(strip_tags($detail->description), 160) ?: 'Text-only post' }}</p>
                                            </div>
                                        @endif
                                    </div>

                                    <div class="card-footer d-flex align-items-center justify-content-between">
                                        <span class="post-status-pill {{ $detail->status == 'active' ? 'is-active' : 'is-inactive' }}">
                                            <i class="fas fa-circle" style="font-size: 6px;"></i>
                                            {{ ucfirst($detail->status) }}
                                        </span>

                                        <div class="form-check form-switch mb-0 ps-0 d-flex align-items-center">
                                            <input class="form-check-input isVerified ms-0 mt-0" type="checkbox"
                                                data-uuid="{{ $detail->uuid }}" data-table="posts"
                                                value="{{ $detail->status == 'active' ? 1 : 0 }}"
                                                {{ $detail->status == 'active' ? 'checked' : '' }} />
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="col-12">
                                @include('partials.empty_state', [
                                    'title' => 'No Posts Found',
                                    'description' =>
                                        'Your feed is currently empty. Be the first to share something with the community!',
                                    'action_url' => route('admin.post.add'),
                                    'action_text' => 'Create New Post',
                                    'action_icon' => 'bi bi-plus-lg',
                                ])
                            </div>
                        @endforelse
                    </div>

                    @if (method_exists($details, 'total') && $details->total() > 0)
                        <div class="d-flex flex-stack flex-wrap gap-3 bg-white rounded-3 px-6 py-4 mt-6 shadow-sm border" style="border-color: #eef2f6 !important;">
                            <div class="text-muted fs-7 fw-medium">
                                Showing <span class="text-dark fw-semibold">{{ $details->firstItem() ?? 0 }}</span>
                                to <span class="text-dark fw-semibold">{{ $details->lastItem() ?? 0 }}</span>
                                of <span class="text-dark fw-semibold">{{ $details->total() }}</span> posts
                            </div>
                            <div class="post-pagination-wrap">
                                {!! $details->withQueryString()->links('pagination::bootstrap-5') !!}
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <!-- Image Preview Modal -->
    <div class="modal fade" id="postImagePreviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
                <div class="modal-header border-0 px-5 py-4" style="background: #0f172a; color: #fff;">
                    <div class="d-flex flex-column min-w-0">
                        <h5 class="modal-title fw-bold text-white text-truncate mb-0" id="postPreviewTitle">Post Image</h5>
                        <small class="text-white-50" id="postPreviewAuthor"></small>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <a href="#" id="postPreviewOpenLink" target="_blank" rel="noopener"
                            class="btn btn-sm btn-light bg-opacity-10 text-white border-0"
                            style="background: rgba(255,255,255,0.14);">
                            <i class="bi bi-box-arrow-up-right me-1"></i> Open
                        </a>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                </div>
                <div class="modal-body text-center p-4" style="background: #0b1120;">
                    <img id="postPreviewImg" src="" alt="Preview" class="post-preview-img">
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('click', function (e) {
            var trigger = e.target.closest('.post-image-preview-trigger');
            if (!trigger) return;
            e.preventDefault();

            var src = trigger.getAttribute('data-src');
            var title = trigger.getAttribute('data-title') || 'Post Image';
            var author = trigger.getAttribute('data-author') || '';

            document.getElementById('postPreviewImg').src = src;
            document.getElementById('postPreviewTitle').textContent = title;
            document.getElementById('postPreviewAuthor').textContent = author ? 'Posted by ' + author : '';
            document.getElementById('postPreviewOpenLink').href = src;

            var modalEl = document.getElementById('postImagePreviewModal');
            if (window.bootstrap && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else if (window.$ && $.fn.modal) {
                $(modalEl).modal('show');
            }
        });
    </script>
@endsection
