@extends('layout.app')
@section('content')
    <div class="app-main flex-column flex-row-fluid" id="kt_app_main">
        <div class="d-flex flex-column flex-column-fluid">
            <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
                <div id="kt_app_toolbar_container" class="app-container container-xxl d-flex flex-stack flex-wrap gap-3">
                    <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                        <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">
                            Customer List
                        </h1>
                        <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                            <li class="breadcrumb-item text-muted">
                                <a href="{{ route('admin.dashboard') }}" class="text-muted text-hover-primary">Dashboard</a>
                            </li>
                            <li class="breadcrumb-item">
                                <span class="bullet bg-gray-400 w-5px h-2px"></span>
                            </li>
                            <li class="breadcrumb-item text-dark">Customer</li>
                        </ul>
                    </div>

                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <form action="{{ route('admin.user.list') }}" method="GET"
                            class="d-flex align-items-center flex-wrap gap-2">
                            <div class="position-relative">
                                <i class="fas fa-search position-absolute top-50 translate-middle-y ms-4 text-gray-500"></i>
                                <input type="text" name="keyword" value="{{ request()->get('keyword') }}"
                                    class="form-control form-control-sm ps-11 customer-search-input"
                                    placeholder="Search by name or email...">
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary customer-btn-search px-4">
                                <i class="fas fa-search me-1"></i> Search
                            </button>
                            <a href="{{ route('admin.user.list') }}" class="btn btn-sm btn-light customer-btn-reset px-4">
                                <i class="fas fa-sync-alt me-1"></i> Reset
                            </a>
                        </form>
                        <button type="button" class="btn btn-sm btn-dark customer-btn-add goTo px-4"
                            data-action="{{ route('admin.user.add') }}">
                            <i class="fas fa-plus me-1"></i> Add Customer
                        </button>
                    </div>
                </div>
            </div>

            <div id="kt_app_content" class="app-content flex-column-fluid">
                <div id="kt_app_content_container" class="app-container container-xxl">
                    <div class="card customer-list-card border-0">
                        <div class="table-responsive">
                            <table class="table align-middle customer-table mb-0" id="kt_customers_table">
                                <thead>
                                    <tr>
                                        <th class="ps-6 text-nowrap" style="width: 72px;">Sl No</th>
                                        <th class="text-nowrap">Customer</th>
                                        <th class="text-nowrap">Email</th>
                                        <th class="text-nowrap">KYC Status</th>
                                        <th class="text-nowrap">Joined</th>
                                        <th class="text-nowrap">Status</th>
                                        <th class="text-end pe-6 text-nowrap" style="width: 120px;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($details as $detail)
                                        <tr class="customer-row">
                                            <td class="ps-6 text-muted fw-semibold text-nowrap">
                                                {{ $details->firstItem() ? $details->firstItem() + $loop->index : $loop->iteration }}
                                            </td>

                                            <td class="goTo customer-name-cell"
                                                data-action="{{ route('admin.user.view', $detail->uuid) }}">
                                                <div class="d-flex align-items-center gap-3">
                                                    <div class="position-relative flex-shrink-0">
                                                        <img src="{{ $detail->image_path }}"
                                                            alt="{{ $detail->name ?? 'User' }}"
                                                            width="44" height="44"
                                                            style="width: 44px; height: 44px; object-fit: cover;"
                                                            onerror="this.onerror=null;this.src='{{ asset('assets/media/avatars/blank.png') }}';"
                                                            class="customer-avatar rounded-circle">
                                                        <span
                                                            class="customer-presence-dot {{ $detail->is_online ? 'is-online' : 'is-offline' }}"
                                                            title="{{ $detail->is_online ? 'Online' : 'Offline' }}"></span>
                                                    </div>
                                                    <div class="d-flex flex-column min-w-0">
                                                        <div class="d-flex align-items-center gap-1 flex-nowrap">
                                                            <span class="customer-name text-truncate">
                                                                {{ $detail->name ?? 'N/A' }}
                                                            </span>
                                                            @if ($detail->is_verified_email == 1)
                                                                <i title="Email Verified"
                                                                    class="fas fa-check-circle text-success fs-7 flex-shrink-0"></i>
                                                            @endif
                                                            @if ($detail->is_online)
                                                                <span class="customer-pill pill-online ms-1">Online</span>
                                                            @else
                                                                <span class="customer-pill pill-offline ms-1">Offline</span>
                                                            @endif
                                                        </div>
                                                        <div class="d-flex align-items-center gap-1 customer-subtext text-truncate mt-1">
                                                            @if ($detail->is_online)
                                                                <i class="fas fa-circle text-success" style="font-size: 6px;"></i>
                                                                <span class="text-success fw-semibold">Active now</span>
                                                            @elseif ($detail->last_seen_at)
                                                                <i class="far fa-clock text-muted fs-8"></i>
                                                                <span>Seen {{ \Carbon\Carbon::parse($detail->last_seen_at)->diffForHumans() }}</span>
                                                            @elseif ($detail->last_login_at)
                                                                <i class="far fa-clock text-muted fs-8"></i>
                                                                <span>{{ \Carbon\Carbon::parse($detail->last_login_at, 'GMT')->setTimezone(getCurrentTimeZone())->format('jS M,Y · h:i A') }}</span>
                                                            @else
                                                                <i class="far fa-clock text-muted fs-8"></i>
                                                                <span>Never logged in</span>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>

                                            <td class="text-nowrap">
                                                <span class="customer-email">{{ $detail->email ?? 'N/A' }}</span>
                                            </td>

                                            <td class="text-nowrap">
                                                @if ($detail->kycVerification)
                                                    <div class="d-flex align-items-center gap-2">
                                                        <span class="customer-badge-icon"
                                                            style="background-color: {{ $detail->kycVerification->badgeColor->color_code ?? '#64748b' }};"
                                                            title="{{ $detail->kycVerification->badgeStyle->name ?? 'N/A' }} ({{ $detail->kycVerification->badgeColor->name ?? 'N/A' }})">
                                                            <img src="{{ $detail->kycVerification->badgeStyle->icon_path ?? asset('assets/media/images/no-image.png') }}"
                                                                alt="Badge">
                                                        </span>
                                                        @if ($detail->kycVerification->status === 'pending')
                                                            <a href="{{ route('admin.kyc.view', $detail->kycVerification->id) }}"
                                                                class="customer-pill pill-warning text-decoration-none"
                                                                title="Click to View & Action">
                                                                Pending Action
                                                            </a>
                                                        @elseif ($detail->kycVerification->status === 'approved')
                                                            <span class="customer-pill pill-success">Approved</span>
                                                        @elseif ($detail->kycVerification->status === 'rejected')
                                                            <span class="customer-pill pill-danger">Rejected</span>
                                                        @endif
                                                    </div>
                                                @else
                                                    <span class="customer-pill pill-neutral">Not Submitted</span>
                                                @endif
                                            </td>

                                            <td class="text-nowrap customer-date">
                                                {{ \Carbon\Carbon::parse($detail->created_at)->format('jS M,Y') }}
                                            </td>

                                            <td class="text-nowrap">
                                                <div class="form-check form-switch d-flex align-items-center gap-2 mb-0 ps-0">
                                                    <input type="checkbox" data-uuid="{{ $detail->uuid }}"
                                                        data-table="users" class="form-check-input isVerified ms-0 mt-0"
                                                        id="status_{{ $detail->id }}"
                                                        value="{{ $detail->is_active ?? 0 }}"
                                                        {{ $detail->is_active == 1 ? 'checked' : '' }}>
                                                    <label
                                                        class="form-check-label fw-semibold fs-7 mb-0 {{ $detail->is_active == 1 ? 'text-dark' : 'text-muted' }}"
                                                        for="status_{{ $detail->id }}">
                                                        {{ $detail->is_active == 1 ? 'Active' : 'Inactive' }}
                                                    </label>
                                                </div>
                                            </td>

                                            <td class="text-end pe-6 text-nowrap">
                                                <a href="javascript:void(0)"
                                                    class="btn btn-sm customer-action-btn"
                                                    data-kt-menu-trigger="click"
                                                    data-kt-menu-placement="bottom-end">
                                                    Actions <i class="fas fa-chevron-down fs-9 ms-1"></i>
                                                </a>
                                                <div class="menu menu-sub menu-sub-dropdown menu-column menu-rounded menu-gray-700 menu-state-bg-light-primary fw-semibold fs-7 w-140px py-2 shadow-sm border"
                                                    data-kt-menu="true">
                                                    <div class="menu-item px-2">
                                                        <a class="menu-link px-3 rounded-2"
                                                            href="{{ route('admin.user.view', $detail->uuid) }}">
                                                            <i class="far fa-eye me-2 text-primary"></i> View
                                                        </a>
                                                    </div>
                                                    <div class="menu-item px-2">
                                                        <a class="menu-link px-3 rounded-2"
                                                            href="{{ route('admin.user.add', $detail->uuid) }}">
                                                            <i class="far fa-edit me-2 text-info"></i> Edit
                                                        </a>
                                                    </div>
                                                    <div class="menu-item px-2">
                                                        <a class="menu-link px-3 rounded-2 text-danger delete-item"
                                                            data-url="{{ route('admin.user.delete', $detail->uuid) }}"
                                                            href="javascript:void(0)">
                                                            <i class="far fa-trash-alt me-2 text-danger"></i> Delete
                                                        </a>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="py-10">
                                                @include('partials.empty_state', [
                                                    'title' => 'No Customers Yet',
                                                    'description' =>
                                                        "We couldn't find any customers in the system. Start by adding your first customer!",
                                                    'action_url' => route('admin.user.add'),
                                                    'action_text' => 'Add Customer',
                                                    'action_icon' => 'fas fa-plus',
                                                ])
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @if ($details->hasPages() || $details->total() > 0)
                            <div class="customer-card-footer d-flex flex-stack flex-wrap gap-3 px-6 py-4">
                                <div class="text-muted fs-7 fw-medium">
                                    Showing <span class="text-dark fw-semibold">{{ $details->firstItem() ?? 0 }}</span>
                                    to <span class="text-dark fw-semibold">{{ $details->lastItem() ?? 0 }}</span>
                                    of <span class="text-dark fw-semibold">{{ $details->total() }}</span> customers
                                </div>
                                <div>
                                    {!! $details->withQueryString()->links('pagination::bootstrap-5') !!}
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    @push('script')
        <script>
            $(document).on('click', '.delete-item', function() {
                var url = $(this).data('url');
                Swal.fire({
                    title: 'Are you sure?',
                    text: "You want to delete this customer!",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#3085d6',
                    cancelButtonColor: '#d33',
                    confirmButtonText: 'Yes, delete it!'
                }).then((result) => {
                    if (result.isConfirmed) {
                        $.ajax({
                            url: url,
                            type: 'GET',
                            success: function(response) {
                                if (response.status) {
                                    Swal.fire(
                                        'Deleted!',
                                        response.message,
                                        'success'
                                    ).then(() => {
                                        location.reload();
                                    });
                                } else {
                                    Swal.fire(
                                        'Error!',
                                        response.message,
                                        'error'
                                    );
                                }
                            }
                        });
                    }
                })
            });
        </script>
    @endpush

    <style>
        .customer-search-input {
            width: 220px;
                height: 38px;
                background: #ffffff;
                border: 1px solid #e2e8f0;
                border-radius: 10px;
                font-size: 0.875rem;
                color: #0f172a;
                transition: all 0.2s ease;
            }

            .customer-search-input:focus {
                border-color: #7c3aed;
                box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.12);
                background: #ffffff;
            }

            .customer-btn-search,
            .customer-btn-reset,
            .customer-btn-add {
                height: 38px;
                border-radius: 10px;
                font-weight: 600;
                display: inline-flex;
                align-items: center;
                transition: all 0.2s ease;
            }

            .customer-btn-search {
                background: linear-gradient(135deg, #7c3aed 0%, #6366f1 100%);
                border: none;
                color: #fff;
            }

            .customer-btn-search:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 14px rgba(99, 102, 241, 0.28);
                color: #fff;
            }

            .customer-btn-reset {
                background: #ffffff;
                border: 1px solid #e2e8f0;
                color: #334155;
            }

            .customer-btn-reset:hover {
                background: #f8fafc;
                color: #0f172a;
            }

            .customer-btn-add {
                background: #0f172a;
                border: none;
                color: #fff;
            }

            .customer-btn-add:hover {
                background: #1e293b;
                transform: translateY(-1px);
                color: #fff;
            }

            .customer-list-card {
                background: #ffffff;
                border-radius: 16px;
                overflow: hidden;
                box-shadow: 0 4px 20px rgba(15, 23, 42, 0.06);
                border: 1px solid #eef2f6 !important;
            }

            .customer-table thead tr {
                background: #f8fafc;
                border-bottom: 1px solid #e2e8f0;
            }

            .customer-table thead th {
                padding-top: 14px;
                padding-bottom: 14px;
                font-size: 0.72rem;
                font-weight: 700;
                letter-spacing: 0.06em;
                text-transform: uppercase;
                color: #64748b;
                border-bottom: 0;
            }

            .customer-table tbody tr.customer-row {
                border-bottom: 1px solid #f1f5f9;
                transition: background-color 0.15s ease;
            }

            .customer-table tbody tr.customer-row:last-child {
                border-bottom: 0;
            }

            .customer-table tbody tr.customer-row:hover {
                background-color: #f8faff;
            }

            .customer-table tbody td {
                padding-top: 14px;
                padding-bottom: 14px;
                vertical-align: middle;
                font-size: 0.875rem;
            }

            .customer-name-cell {
                cursor: pointer;
                min-width: 220px;
            }

            .customer-avatar {
                width: 44px;
                height: 44px;
                object-fit: cover;
                border: 2px solid #e2e8f0;
                background: #f1f5f9;
            }

            .customer-presence-dot {
                position: absolute;
                right: 1px;
                bottom: 1px;
                width: 11px;
                height: 11px;
                border-radius: 50%;
                border: 2px solid #ffffff;
            }

            .customer-presence-dot.is-online {
                background: #10b981;
            }

            .customer-presence-dot.is-offline {
                background: #94a3b8;
            }

            .customer-name {
                font-size: 0.92rem;
                font-weight: 600;
                color: #0f172a;
                line-height: 1.2;
            }

            .customer-name-cell:hover .customer-name {
                color: #6366f1;
            }

            .customer-subtext {
                font-size: 0.76rem;
                color: #64748b;
                line-height: 1.2;
            }

            .customer-email {
                color: #334155;
                font-weight: 500;
                font-size: 0.86rem;
            }

            .customer-date {
                color: #475569;
                font-size: 0.84rem;
                font-weight: 500;
            }

            .customer-pill {
                display: inline-flex;
                align-items: center;
                padding: 3px 10px;
                border-radius: 999px;
                font-size: 0.72rem;
                font-weight: 600;
                line-height: 1.3;
                white-space: nowrap;
            }

            .pill-online {
                background: #ecfdf5;
                color: #059669;
                border: 1px solid #a7f3d0;
            }

            .pill-offline {
                background: #f1f5f9;
                color: #475569;
                border: 1px solid #cbd5e1;
            }

            .pill-neutral {
                background: #f8fafc;
                color: #475569;
                border: 1px solid #cbd5e1;
                padding: 5px 12px;
            }

            .pill-success {
                background: #ecfdf5;
                color: #047857;
                border: 1px solid #a7f3d0;
                padding: 5px 12px;
            }

            .pill-warning {
                background: #fffbeb;
                color: #b45309;
                border: 1px solid #fcd34d;
                padding: 5px 12px;
            }

            .pill-danger {
                background: #fef2f2;
                color: #b91c1c;
                border: 1px solid #fecaca;
                padding: 5px 12px;
            }

            .customer-badge-icon {
                width: 30px;
                height: 30px;
                min-width: 30px;
                border-radius: 50%;
                padding: 5px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                box-shadow: 0 2px 6px rgba(15, 23, 42, 0.12);
            }

            .customer-badge-icon img {
                max-width: 100%;
                max-height: 100%;
                object-fit: contain;
            }

            .customer-table .form-check-input.isVerified {
                cursor: pointer;
                width: 2.4em;
                height: 1.3em;
            }

            .customer-table .form-check-input.isVerified:checked {
                background-color: #7c3aed;
                border-color: #7c3aed;
            }

            .customer-action-btn {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                color: #334155;
                border-radius: 8px;
                font-weight: 600;
                font-size: 0.78rem;
                padding: 6px 12px;
                transition: all 0.15s ease;
            }

            .customer-action-btn:hover {
                background: #eef2ff;
                border-color: #c7d2fe;
                color: #4f46e5;
            }

            .customer-card-footer {
                background: #f8fafc;
                border-top: 1px solid #eef2f6;
            }

        .customer-card-footer .pagination {
            margin-bottom: 0;
        }
    </style>
@endsection
