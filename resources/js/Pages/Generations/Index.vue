<script setup>
import { SIZE_LABELS } from '@/generations';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';

const props = defineProps({
    generations: { type: Object, required: true },
});

const STATUS = {
    pending: { label: 'Sending', classes: 'bg-gray-100 text-gray-700' },
    queued: { label: 'Queued', classes: 'bg-gray-100 text-gray-700' },
    processing: { label: 'Processing', classes: 'bg-blue-50 text-blue-700' },
    succeeded: { label: 'Succeeded', classes: 'bg-green-50 text-green-700' },
    failed: { label: 'Failed', classes: 'bg-red-50 text-red-700' },
};

const status = (generation) =>
    generation.retrying
        ? { label: 'Waiting for capacity', classes: 'bg-amber-50 text-amber-800' }
        : STATUS[generation.status];

const isFinished = (generation) => ['succeeded', 'failed'].includes(generation.status);

// Ask our own server (not Pixelforge) for fresh statuses while anything is still running.
const inFlight = computed(() => props.generations.data.some((generation) => !isFinished(generation)));
const { start, stop } = usePoll(3000, { only: ['generations', 'auth'] }, { autoStart: false });
watch(inFlight, (running) => (running ? start() : stop()), { immediate: true });

// Pixelforge's image links expire; show a placeholder instead of a broken image.
const brokenImages = reactive(new Set());

const formatDate = (iso) =>
    new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
</script>

<template>
    <Head title="History" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">History</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="generations.data.length === 0"
                    class="bg-white p-10 text-center shadow-sm sm:rounded-lg"
                >
                    <p class="text-gray-600">You haven't generated any images yet.</p>
                    <Link
                        :href="route('generations.create')"
                        class="mt-3 inline-block font-medium text-indigo-600 hover:text-indigo-800"
                    >
                        Generate your first image
                    </Link>
                </div>

                <article
                    v-for="generation in generations.data"
                    :key="generation.id"
                    class="flex flex-col gap-5 bg-white p-5 shadow-sm sm:flex-row sm:rounded-lg"
                >
                    <div
                        class="flex aspect-square w-full shrink-0 items-center justify-center overflow-hidden rounded-md bg-gray-100 sm:w-48"
                    >
                        <a
                            v-if="generation.image_url && !brokenImages.has(generation.id)"
                            :href="generation.image_url"
                            target="_blank"
                            rel="noopener"
                            class="h-full w-full"
                        >
                            <img
                                :src="generation.image_url"
                                :alt="generation.prompt"
                                class="h-full w-full object-contain"
                                loading="lazy"
                                @error="brokenImages.add(generation.id)"
                            />
                        </a>
                        <p v-else-if="generation.status === 'succeeded'" class="px-4 text-center text-sm text-gray-500">
                            Image link expired
                        </p>
                        <p v-else-if="generation.status === 'failed'" class="text-sm text-gray-400">No image</p>
                        <div v-else class="flex flex-col items-center gap-2 text-sm text-gray-500">
                            <span
                                class="h-6 w-6 animate-spin rounded-full border-2 border-gray-300 border-t-indigo-600 motion-reduce:animate-none"
                                aria-hidden="true"
                            />
                            {{ status(generation).label }}…
                        </div>
                    </div>

                    <div class="min-w-0 flex-1 space-y-3">
                        <div class="flex items-start justify-between gap-4">
                            <p class="whitespace-pre-line break-words text-gray-900">{{ generation.prompt }}</p>
                            <span
                                role="status"
                                class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-medium"
                                :class="status(generation).classes"
                            >
                                {{ status(generation).label }}
                            </span>
                        </div>

                        <p class="text-sm text-gray-500">
                            {{ SIZE_LABELS[generation.size] ?? generation.size }} ({{ generation.size }})
                            · <span class="capitalize">{{ generation.quality }}</span> quality
                            <template v-if="generation.reference_images.length">
                                · {{ generation.reference_images.length }} reference
                                {{ generation.reference_images.length === 1 ? 'image' : 'images' }}
                            </template>
                            · {{ formatDate(generation.created_at) }}
                        </p>

                        <dl class="grid grid-cols-2 gap-4 text-sm sm:max-w-md">
                            <div>
                                <dt class="text-gray-500">Estimated</dt>
                                <dd class="tabular-nums text-gray-900">
                                    ~${{ generation.estimated_cost }}
                                    <span class="text-gray-500">(max ${{ generation.max_cost }})</span>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-gray-500">Charged</dt>
                                <dd class="tabular-nums text-gray-900">
                                    <template v-if="generation.status === 'failed'">$0.00 · not charged</template>
                                    <template v-else-if="generation.charged !== null">${{ generation.charged }}</template>
                                    <span v-else class="text-gray-500">
                                        Up to ${{ generation.max_cost }} held until it finishes
                                    </span>
                                </dd>
                            </div>
                        </dl>

                        <p v-if="generation.retrying" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            The image service is busy right now. We'll keep retrying automatically for up to 15
                            minutes; you won't be charged if it doesn't go through.
                        </p>

                        <p
                            v-if="generation.error_message"
                            class="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700"
                        >
                            {{ generation.error_message }}
                        </p>

                        <Link
                            v-if="generation.status === 'failed'"
                            :href="route('generations.create', { from: generation.id })"
                            class="inline-block text-sm font-medium text-indigo-600 hover:text-indigo-800"
                        >
                            Edit and try again
                        </Link>
                    </div>
                </article>

                <nav
                    v-if="generations.links.prev || generations.links.next"
                    class="flex justify-between text-sm font-medium"
                    aria-label="Pagination"
                >
                    <Link v-if="generations.links.prev" :href="generations.links.prev" class="text-indigo-600 hover:text-indigo-800">
                        ← Newer
                    </Link>
                    <span v-else />
                    <Link v-if="generations.links.next" :href="generations.links.next" class="text-indigo-600 hover:text-indigo-800">
                        Older →
                    </Link>
                </nav>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
