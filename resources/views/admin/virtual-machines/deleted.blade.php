@extends('layouts.admin')
@section('title', 'ماشین مجازی حذف‌شده')
@section('content')
    <div class="mx-auto max-w-3xl space-y-4 p-6">
        <a href="{{ route('admin.virtual-machines.index') }}" class="text-sm font-bold text-blue-700">بازگشت به ماشین‌های مجازی</a>
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-6">
            <h1 class="text-xl font-black">{{ $vm->display_name }}</h1>
            <p>شناسه ماشین <span dir="ltr">#{{ $vm->id }}</span></p>
            <p>وضعیت: حذف‌شده</p>
            @if ($vm->deleted_at)
                <p>زمان حذف <time datetime="{{ $vm->deleted_at->toIso8601String() }}" dir="ltr">{{ $vm->deleted_at->copy()->timezone('Asia/Tehran')->format('Y-m-d H:i') }}</time></p>
            @endif
        </section>
    </div>
@endsection
