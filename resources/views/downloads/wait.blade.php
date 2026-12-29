<x-layouts::site :title="__('Downloads are busy')">
    <div class="mx-auto w-full max-w-2xl space-y-4 px-4 py-16 sm:px-6">
        <h1 class="text-2xl font-semibold">{{ __('Please wait a moment') }}</h1>
        <p class="text-zinc-600 dark:text-zinc-400">{{ $reason }}</p>
        <p class="text-zinc-600 dark:text-zinc-400">{{ __('Your purchase is safe and your download link still works.') }}</p>
    </div>
</x-layouts::site>
