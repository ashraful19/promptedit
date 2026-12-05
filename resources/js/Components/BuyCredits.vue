<script setup>
import InputError from '@/Components/InputError.vue';
import { useForm } from '@inertiajs/vue3';

defineProps({
    packs: { type: Array, required: true },
});

const form = useForm({ amount: null });

function buy(amount) {
    form.amount = amount;
    form.post(route('credits.store'), { preserveScroll: true });
}
</script>

<template>
    <div>
        <p class="text-sm font-medium text-gray-700">Buy credits</p>
        <div class="mt-2 grid grid-cols-3 gap-2">
            <button
                v-for="amount in packs"
                :key="amount"
                type="button"
                class="rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:opacity-50"
                :disabled="form.processing"
                @click="buy(amount)"
            >
                +${{ amount }}
            </button>
        </div>
        <p class="mt-1 text-xs text-gray-500">Demo purchase: no payment is taken.</p>
        <InputError class="mt-1" :message="form.errors.amount" />
    </div>
</template>
