@if(!empty($cityInterlinks) && ($cityInterlinks['enabled'] || $cityInterlinks['link_back_to_primary']))
    <section class="mb-6 border-b border-gray-100 pb-6" aria-label="城市分站导航">
        @if(!empty($cityInterlinks['items']))
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-500">
                    {{ $citySubsite?->region?->province_short_name ? $citySubsite->region->province_short_name.'及周边城市分站' : '城市分站导航' }}
                </h3>
                <div class="flex flex-wrap items-center gap-3 text-xs">
                    @if($cityInterlinks['link_back_to_primary'])
                        <a href="{{ $cityInterlinks['primary_url'] }}" class="text-blue-600 hover:text-blue-800">返回主站（{{ $cityInterlinks['primary_name'] }}）</a>
                    @endif
                    @if(!empty($cityInterlinks['directory_url']))
                        <a href="{{ $cityInterlinks['directory_url'] }}" class="text-gray-500 hover:text-gray-900">全国城市分站</a>
                    @endif
                </div>
            </div>
            <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                @foreach($cityInterlinks['items'] as $link)
                    <a href="{{ $link['url'] }}" class="text-gray-600 hover:text-blue-600">{{ $link['name'] }}</a>
                @endforeach
            </div>
        @elseif($cityInterlinks['link_back_to_primary'])
            <div class="flex flex-wrap items-center justify-center gap-4 text-xs">
                <a href="{{ $cityInterlinks['primary_url'] }}" class="text-blue-600 hover:text-blue-800">返回主站（{{ $cityInterlinks['primary_name'] }}）</a>
                @if(!empty($cityInterlinks['directory_url']))
                    <a href="{{ $cityInterlinks['directory_url'] }}" class="text-gray-500 hover:text-gray-900">全国城市分站</a>
                @endif
            </div>
        @endif
    </section>
@elseif(!empty($primaryCityDirectoryUrl))
    <div class="mb-4 text-center">
        <a href="{{ $primaryCityDirectoryUrl }}" class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-blue-600">全国城市分站导航</a>
    </div>
@endif
