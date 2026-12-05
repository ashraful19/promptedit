<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    filters: { type: Object, required: true },
    days: { type: Array, required: true },
    totals: { type: Object, required: true },
    usageError: { type: String, default: null },
    unfinished: { type: Number, required: true },
});

const form = useForm({ ...props.filters });

function apply() {
    form.get(route('admin.report'), { preserveState: true });
}
</script>

<template>
    <Head title="Admin report" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Admin report</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <form class="flex flex-wrap items-end gap-4 bg-white p-5 shadow-sm sm:rounded-lg" @submit.prevent="apply">
                    <div>
                        <InputLabel for="from" value="From (UTC)" />
                        <TextInput id="from" v-model="form.from" type="date" class="mt-1 block" />
                    </div>
                    <div>
                        <InputLabel for="to" value="To (UTC)" />
                        <TextInput id="to" v-model="form.to" type="date" class="mt-1 block" />
                    </div>
                    <PrimaryButton :disabled="form.processing">Show</PrimaryButton>
                    <InputError class="w-full" :message="form.errors.from || form.errors.to" />
                </form>

                <dl class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <div class="bg-white p-5 shadow-sm sm:rounded-lg">
                        <dt class="text-sm text-gray-500">Credit spend (users charged)</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">${{ totals.charged }}</dd>
                    </div>
                    <div class="bg-white p-5 shadow-sm sm:rounded-lg">
                        <dt class="text-sm text-gray-500">Provider costs (our records)</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">${{ totals.provider_cost }}</dd>
                    </div>
                    <div class="bg-white p-5 shadow-sm sm:rounded-lg">
                        <dt class="text-sm text-gray-500">Profit</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">${{ totals.profit }}</dd>
                    </div>
                    <div class="bg-white p-5 shadow-sm sm:rounded-lg">
                        <dt class="text-sm text-gray-500">Pixelforge reports</dt>
                        <dd class="mt-1 text-2xl font-semibold tabular-nums">
                            <template v-if="totals.pixelforge_cost !== null">${{ totals.pixelforge_cost }}</template>
                            <template v-else>—</template>
                        </dd>
                        <p
                            v-if="totals.matches_pixelforge !== null"
                            class="mt-1 text-sm font-medium"
                            :class="totals.matches_pixelforge ? 'text-green-700' : 'text-red-700'"
                        >
                            <template v-if="totals.matches_pixelforge">Matches our records</template>
                            <template v-else>Differs from ours by ${{ totals.difference }}</template>
                        </p>
                    </div>
                </dl>

                <div
                    v-if="totals.matches_pixelforge === false"
                    class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800"
                    role="alert"
                >
                    <p class="font-medium">Pixelforge's figures differ from ours on the days marked ✗. Usual causes:</p>
                    <ul class="mt-1 list-disc ps-5">
                        <li>
                            Results we haven't received yet: {{ unfinished }} generation(s) still in progress.
                            They are picked up within a few minutes.
                        </li>
                        <li>Another app or environment using the same Pixelforge API key.</li>
                    </ul>
                </div>

                <p v-if="usageError" class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-800" role="alert">
                    {{ usageError }}
                </p>

                <div class="overflow-x-auto bg-white shadow-sm sm:rounded-lg">
                    <table class="min-w-full text-sm">
                        <thead class="border-b bg-gray-50 text-left text-gray-600">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-medium">Day / user</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">Generations</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">Credit spend</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">Provider cost</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">Profit</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">Pixelforge reports</th>
                            </tr>
                        </thead>
                        <tbody v-if="days.length === 0">
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-gray-500">
                                    No completed generations in this range.
                                </td>
                            </tr>
                        </tbody>
                        <tbody v-for="day in days" :key="day.date" class="border-b last:border-0">
                            <tr class="bg-gray-50/60 font-medium text-gray-900">
                                <th scope="row" class="px-4 py-2 text-left">{{ day.date }}</th>
                                <td class="px-4 py-2 text-right tabular-nums">{{ day.generations }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ day.charged }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ day.provider_cost }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ day.profit }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">
                                    <template v-if="day.pixelforge_cost !== null">
                                        ${{ day.pixelforge_cost }}
                                        <span :class="day.matches_pixelforge ? 'text-green-700' : 'text-red-700'">
                                            <span aria-hidden="true">{{ day.matches_pixelforge ? '✓' : '✗' }}</span>
                                            <span class="sr-only">
                                                {{ day.matches_pixelforge ? 'matches our records' : 'differs from our records' }}
                                            </span>
                                        </span>
                                        <span v-if="day.difference" class="block text-xs text-red-700">
                                            {{ day.difference }} vs ours
                                        </span>
                                    </template>
                                    <template v-else>—</template>
                                </td>
                            </tr>
                            <tr v-for="user in day.users" :key="`${day.date}-${user.user_id ?? 'deleted'}`" class="text-gray-700">
                                <td class="px-4 py-2 pl-8">
                                    {{ user.name }}
                                    <span v-if="user.email" class="text-gray-500">· {{ user.email }}</span>
                                </td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ user.generations }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ user.charged }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ user.provider_cost }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">${{ user.profit }}</td>
                                <td />
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p class="text-xs text-gray-500">
                    Days are UTC and a generation counts on the day it completed, as Pixelforge bills it. Pixelforge's
                    figures come from <code>GET /v1/usage</code> for this environment's API key.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
