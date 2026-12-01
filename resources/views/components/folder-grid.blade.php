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

    <ul x-bind:data-view="view" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5 data-[view=list]:grid-cols-1 data-[view=list]:gap-2">
        @foreach ($folders as $folder)
            <li>
                <a href="{{ route('folders.show', $folder) }}" class="flex h-full items-center gap-3 rounded-lg border border-zinc-200 p-3 hover:border-accent dark:border-zinc-700">
                    <img src="{{ $folder->imageUrl() }}" alt="" class="size-10 shrink-0 rounded object-contain" loading="lazy">
                    <span class="min-w-0 font-medium break-words">{{ $folder->name }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</section>
