@props(['folders', 'heading'])

{{-- Grid or list; the visitor's choice is remembered in their browser and used for every folder list. --}}
<section aria-labelledby="folders-heading" class="space-y-4" x-data="{ view: $persist('grid').as('folder-view') }">
    <div class="flex items-center justify-between gap-4">
        <h2 id="folders-heading" class="text-lg font-semibold">{{ $heading }}</h2>
        <div role="group" aria-label="{{ __('Show folders as') }}" class="flex gap-1">
            <flux:button size="sm" variant="ghost" icon="squares-2x2" :aria-label="__('Grid')"
                x-on:click="view = 'grid'" x-bind:aria-pressed="view === 'grid'"
                x-bind:class="view === 'grid' && 'bg-zinc-800/10 dark:bg-white/15'" />
            <flux:button size="sm" variant="ghost" icon="list-bullet" :aria-label="__('List')"
                x-on:click="view = 'list'" x-bind:aria-pressed="view === 'list'"
                x-bind:class="view === 'list' && 'bg-zinc-800/10 dark:bg-white/15'" />
        </div>
    </div>

    {{-- Grid: a large image with the name under it, like a file explorer. List: a small image beside the name. --}}
    <ul x-bind:data-view="view" class="group grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-6 data-[view=list]:grid-cols-1 data-[view=list]:gap-2">
        @foreach ($folders as $folder)
            <li>
                <a href="{{ route('folders.show', $folder) }}" class="flex h-full flex-col items-center gap-2 rounded-lg border border-zinc-200 p-3 text-center hover:border-accent group-data-[view=list]:flex-row group-data-[view=list]:gap-3 group-data-[view=list]:text-left dark:border-zinc-700">
                    <img src="{{ $folder->imageUrl() }}" alt="" class="size-16 shrink-0 rounded object-contain group-data-[view=list]:size-10 sm:size-20" loading="lazy">
                    <span class="w-full min-w-0 font-medium break-words group-data-[view=list]:w-auto">{{ $folder->name }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</section>
