@extends('template')

@section('content')
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <h1 class="m-0"><i class="fas fa-bell"></i> Notifikasi</h1>
            </div>
        </div>

        <div class="content">
            <div class="container-fluid">
                @if ($message = Session::get('success'))
                    <div class="alert alert-success">{{ $message }}</div>
                @endif

                <div class="card">
                    <div class="card-body">
                        @forelse ($notifications as $notification)
                            <div class="d-flex justify-content-between align-items-center border-bottom py-3">
                                <div class="{{ $notification->read_at ? 'text-muted' : 'font-weight-bold' }}">
                                    <a href="{{ $notification->data['url'] }}">
                                        {{ $notification->data['message'] }}
                                    </a>
                                    <div><small>{{ $notification->created_at->format('d-m-Y H:i') }}</small></div>
                                </div>
                                @if (!$notification->read_at)
                                    <form action="{{ route('notifications.read', $notification->id) }}" method="POST">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Tandai dibaca</button>
                                    </form>
                                @endif
                            </div>
                        @empty
                            <p class="text-center text-muted mb-0">Belum ada notifikasi.</p>
                        @endforelse

                        <div class="mt-3">{{ $notifications->links() }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
