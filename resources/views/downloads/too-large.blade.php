<x-layouts::site :title="__('File too large to download here')">
    <div class="mx-auto w-full max-w-2xl space-y-4 px-4 py-16 sm:px-6">
        <h1 class="text-2xl font-semibold">{{ __('This file is too large for our server right now') }}</h1>
        <p class="text-zinc-600 dark:text-zinc-400">{{ __('We are working on it. Please contact support and we will get the file to you.') }}</p>
        <p class="text-zinc-600 dark:text-zinc-400">{{ __('Your purchase is safe and your download link still works.') }}</p>
    </div>
</x-layouts::site>
