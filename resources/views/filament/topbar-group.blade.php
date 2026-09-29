{{--
    The group's name in the topbar on phones and tablets, where the sidebar
    with the group switcher is folded away. It takes the logo's place there.
--}}
@php
    $group = filament()->getTenant();
@endphp

@if ($group)
    <a href="{{ filament()->getHomeUrl() }}" class="truncate text-base font-semibold text-gray-950 lg:hidden dark:text-white" data-topbar-group>
        {{ $group->name }}
    </a>
@endif
