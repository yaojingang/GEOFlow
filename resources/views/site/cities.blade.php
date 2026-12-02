@extends('site.layout')

@section('content')
    <section class="site-container px-4 sm:px-6 lg:px-8 py-12">
        <div class="mb-8 border-b border-gray-200 pb-6">
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">全国城市分站</h1>
            <p class="mt-2 text-sm text-gray-600">
                共覆盖 {{ count($groups) }} 个省级行政区、{{ $totalSubsites }} 个已上线城市分站，点击直达对应本地分站。
            </p>
        </div>

        <div class="space-y-8">
            @foreach ($groups as $group)
                <div class="rounded-xl border border-gray-200 bg-white p-6">
                    <div class="mb-4 flex items-center justify-between gap-4 border-b border-gray-100 pb-3">
                        <h2 class="text-lg font-semibold text-gray-900">{{ $group['province_name'] }}</h2>
                        <span class="text-xs font-medium text-gray-500">{{ count($group['subsites']) }} 个分站</span>
                    </div>
                    <div class="flex flex-wrap gap-2.5">
                        @foreach ($group['subsites'] as $item)
                            <a href="{{ $item['url'] }}"
                               class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-gray-50 px-3 py-1.5 text-sm text-gray-700 transition hover:border-blue-300 hover:bg-blue-50 hover:text-blue-700">
                                <span>{{ $item['name'] }}</span>
                                @if ($item['article_count'] > 0)
                                    <span class="text-xs text-gray-400">({{ $item['article_count'] }})</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endsection
