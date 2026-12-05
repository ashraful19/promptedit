<script setup>
import BuyCredits from '@/Components/BuyCredits.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

defineProps({
    sizes: { type: Array, required: true },
    qualities: { type: Array, required: true },
});

const MAX_PROMPT_LENGTH = 4000;
const MAX_REFERENCE_IMAGES = 4;
const SIZE_LABELS = {
    '1024x1024': 'Square',
    '1536x1024': 'Landscape',
    '1024x1536': 'Portrait',
};

const page = usePage();

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});

// Pixelforge counts Unicode characters (like PHP's mb_strlen), not UTF-16 units.
const characters = computed(() => [...form.prompt.trim()].length);
const referenceImages = computed(() =>
    form.reference_images.map((url) => url.trim()).filter(Boolean),
);

const quote = ref(null);
const quoteError = ref(null);
let quoteTimer = null;
let latestQuote = 0;

async function fetchQuote() {
    const request = ++latestQuote;

    try {
        const response = await fetch(
            route('generations.estimate', {
                characters: characters.value,
                size: form.size,
                quality: form.quality,
                reference_images: referenceImages.value.length,
            }),
            { headers: { Accept: 'application/json' } },
        );
        const body = await response.json();

        if (request !== latestQuote) return; // a newer quote is on its way

        if (!response.ok) {
            throw new Error(Object.values(body.errors ?? {})[0]?.[0] ?? body.message);
        }

        quote.value = body;
        quoteError.value = null;
    } catch (error) {
        if (request !== latestQuote) return;
        quote.value = null;
        quoteError.value = error.message || 'Could not load the price.';
    }
}

watch(
    [
        characters,
        () => form.size,
        () => form.quality,
        () => referenceImages.value.length,
        () => page.props.auth.balance,
    ],
    () => {
        clearTimeout(quoteTimer);
        quoteTimer = setTimeout(fetchQuote, 250);
    },
    { immediate: true },
);

const canSubmit = computed(
    () => characters.value > 0 && !form.processing && quote.value?.affordable !== false,
);

function addReferenceImage() {
    form.reference_images.push('');
}

function removeReferenceImage(index) {
    form.reference_images.splice(index, 1);
}

function submit() {
    form.transform((data) => ({ ...data, reference_images: referenceImages.value })).post(
        route('generations.store'),
    );
}
</script>

<template>
    <Head title="Generate" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Generate an image</h2>
        </template>

        <div class="py-8">
            <form
                class="mx-auto grid max-w-7xl gap-6 px-4 sm:px-6 lg:grid-cols-3 lg:px-8"
                @submit.prevent="submit"
            >
                <div class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg lg:col-span-2">
                    <div>
                        <div class="flex items-baseline justify-between">
                            <InputLabel for="prompt" value="Prompt" />
                            <span
                                class="text-xs tabular-nums"
                                :class="characters > MAX_PROMPT_LENGTH ? 'text-red-600' : 'text-gray-500'"
                            >
                                {{ characters.toLocaleString() }} / {{ MAX_PROMPT_LENGTH.toLocaleString() }}
                            </span>
                        </div>
                        <textarea
                            id="prompt"
                            v-model="form.prompt"
                            rows="5"
                            required
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="A lighthouse on a cliff at dawn, oil painting"
                        />
                        <InputError class="mt-2" :message="form.errors.prompt" />
                    </div>

                    <fieldset>
                        <legend class="block text-sm font-medium text-gray-700">Size</legend>
                        <div class="mt-2 grid grid-cols-3 gap-3">
                            <label
                                v-for="size in sizes"
                                :key="size"
                                class="flex cursor-pointer flex-col items-center rounded-md border px-3 py-2 text-sm has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-indigo-500"
                            >
                                <input v-model="form.size" type="radio" name="size" :value="size" class="sr-only" />
                                <span class="font-medium text-gray-900">{{ SIZE_LABELS[size] ?? size }}</span>
                                <span class="text-xs text-gray-500">{{ size }}</span>
                            </label>
                        </div>
                        <InputError class="mt-2" :message="form.errors.size" />
                    </fieldset>

                    <fieldset>
                        <legend class="block text-sm font-medium text-gray-700">Quality</legend>
                        <div class="mt-2 grid grid-cols-3 gap-3">
                            <label
                                v-for="quality in qualities"
                                :key="quality"
                                class="cursor-pointer rounded-md border px-3 py-2 text-center text-sm font-medium capitalize text-gray-900 has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-indigo-500"
                            >
                                <input v-model="form.quality" type="radio" name="quality" :value="quality" class="sr-only" />
                                {{ quality }}
                            </label>
                        </div>
                        <InputError class="mt-2" :message="form.errors.quality" />
                    </fieldset>

                    <div>
                        <InputLabel value="Reference images (optional)" />
                        <p class="text-xs text-gray-500">
                            Image URLs to guide the style. Each one adds a fixed cost.
                        </p>
                        <div
                            v-for="(url, index) in form.reference_images"
                            :key="index"
                            class="mt-2"
                        >
                            <div class="flex gap-2">
                                <TextInput
                                    v-model="form.reference_images[index]"
                                    type="url"
                                    class="block w-full"
                                    placeholder="https://example.com/style.png"
                                    :aria-label="`Reference image ${index + 1}`"
                                />
                                <button
                                    type="button"
                                    class="rounded-md px-3 text-sm text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                                    @click="removeReferenceImage(index)"
                                >
                                    Remove
                                </button>
                            </div>
                            <InputError class="mt-1" :message="form.errors[`reference_images.${index}`]" />
                        </div>
                        <button
                            v-if="form.reference_images.length < MAX_REFERENCE_IMAGES"
                            type="button"
                            class="mt-2 text-sm font-medium text-indigo-600 hover:text-indigo-800"
                            @click="addReferenceImage"
                        >
                            + Add reference image
                        </button>
                        <InputError class="mt-2" :message="form.errors.reference_images" />
                    </div>
                </div>

                <aside class="h-fit space-y-4 bg-white p-6 shadow-sm sm:rounded-lg">
                    <h3 class="text-sm font-medium text-gray-700">Cost</h3>

                    <div v-if="quote" aria-live="polite">
                        <p class="text-3xl font-semibold tabular-nums text-gray-900">~${{ quote.estimate }}</p>
                        <p class="mt-1 text-sm text-gray-600">
                            At most <span class="font-medium tabular-nums">${{ quote.max }}</span>
                        </p>
                        <p class="mt-3 text-xs leading-5 text-gray-500">
                            The exact price depends on how much the model thinks, which is only known once
                            the image is ready. We reserve the maximum from your credits and refund the
                            difference. Failed generations are free.
                        </p>
                    </div>
                    <p v-else-if="quoteError" class="text-sm text-red-600" role="alert">{{ quoteError }}</p>
                    <p v-else class="text-sm text-gray-500">Calculating…</p>

                    <p class="border-t pt-4 text-sm text-gray-600">
                        Your credits:
                        <span class="font-medium tabular-nums text-gray-900">${{ $page.props.auth.balance }}</span>
                    </p>

                    <p v-if="quote && !quote.affordable" class="text-sm text-amber-700" role="alert">
                        You need at least ${{ quote.max }} in credits for this generation.
                    </p>
                    <InputError :message="form.errors.credits" />

                    <PrimaryButton class="w-full justify-center" :disabled="!canSubmit">
                        {{ form.processing ? 'Starting…' : 'Generate' }}
                    </PrimaryButton>

                    <BuyCredits class="border-t pt-4" />
                </aside>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
