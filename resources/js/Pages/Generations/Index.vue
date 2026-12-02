<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, watch } from 'vue';

const props = defineProps({
	generations: Array,
});

const REFRESH_EVERY_MILLISECONDS = 3000;

const statusLabels = {
	submitting: 'Sending',
	queued: 'Queued',
	processing: 'Processing',
	succeeded: 'Done',
	failed: 'Failed',
};

const statusClasses = {
	submitting: 'bg-gray-100 text-gray-700',
	queued: 'bg-amber-100 text-amber-800',
	processing: 'bg-blue-100 text-blue-800',
	succeeded: 'bg-green-100 text-green-800',
	failed: 'bg-red-100 text-red-800',
};

const hasUnfinishedGenerations = computed(() =>
	props.generations.some((generation) => !generation.is_final && !generation.needs_review),
);

function statusLabel(generation) {
	if (generation.needs_review) {
		return 'Needs review';
	}

	if (generation.is_awaiting_confirmation) {
		return 'Awaiting confirmation';
	}

	return generation.is_retrying ? 'Still trying to send' : statusLabels[generation.status];
}
let refreshTimer = null;

/**
 * While anything is still in progress, reload just the generations every few seconds. Status
 * changes arrive from webhooks and polling on the server; the page only needs to fetch them.
 */
function startRefreshing() {
	if (refreshTimer !== null) {
		return;
	}

	refreshTimer = setInterval(() => {
		router.reload({ only: ['generations'] });
	}, REFRESH_EVERY_MILLISECONDS);
}

function stopRefreshing() {
	clearInterval(refreshTimer);
	refreshTimer = null;
}

watch(
	hasUnfinishedGenerations,
	(isRefreshNeeded) => {
		if (isRefreshNeeded) {
			startRefreshing();
		} else {
			stopRefreshing();
		}
	},
	{ immediate: true },
);

onBeforeUnmount(stopRefreshing);

/**
 * Some error messages, including Pixelforge's, already say there was no charge.
 */
function failureText(generation) {
	const message = generation.error_message ?? 'The generation failed.';

	return /not charged/i.test(message) ? message : `${message} You were not charged.`;
}

function formatDate(isoDate) {
	return new Date(isoDate).toLocaleString();
}
</script>

<template>
	<Head title="History" />

	<AuthenticatedLayout>
		<template #header>
			<div class="flex items-center justify-between">
				<h2 class="text-xl font-semibold leading-tight text-gray-800">Your generations</h2>
				<span v-if="hasUnfinishedGenerations" class="text-xs text-gray-500">Updating live…</span>
			</div>
		</template>

		<div class="py-12">
			<div class="mx-auto max-w-5xl space-y-4 sm:px-6 lg:px-8">
				<div v-if="generations.length === 0" class="bg-white p-6 text-gray-600 shadow-sm sm:rounded-lg">
					Nothing here yet.
					<Link :href="route('generations.create')" class="text-indigo-600 underline">Generate your first image</Link>.
				</div>

				<article
					v-for="generation in generations"
					:key="generation.id"
					class="flex flex-col gap-4 bg-white p-4 shadow-sm sm:flex-row sm:rounded-lg"
				>
					<div class="flex h-40 w-full shrink-0 items-center justify-center overflow-hidden rounded bg-gray-50 sm:w-40">
						<img
							v-if="generation.image_url"
							:src="generation.image_url"
							:alt="generation.prompt"
							class="h-full w-full object-cover"
							loading="lazy"
						/>
						<span v-else-if="generation.image_expired" class="px-2 text-center text-xs text-gray-400">
							Image link expired (Pixelforge keeps images for 24 hours)
						</span>
						<span v-else-if="generation.status === 'failed'" class="text-xs text-gray-400">No image</span>
						<span v-else class="text-xs text-gray-400">Waiting…</span>
					</div>

					<div class="min-w-0 flex-1 space-y-2">
						<div class="flex flex-wrap items-center gap-2">
							<span class="rounded px-2 py-0.5 text-xs font-medium" :class="statusClasses[generation.status]">
								{{ statusLabel(generation) }}
							</span>
							<span class="text-xs text-gray-500">
								{{ generation.size }} · {{ generation.quality }}
								<template v-if="generation.reference_image_count > 0">
									· {{ generation.reference_image_count }} reference image(s)
								</template>
								· {{ formatDate(generation.created_at) }}
							</span>
						</div>

						<p class="break-words text-sm text-gray-900">{{ generation.prompt }}</p>

						<dl class="grid grid-cols-2 gap-2 text-sm sm:grid-cols-3">
							<div>
								<dt class="text-xs text-gray-500">Estimated</dt>
								<dd :title="generation.estimated_price.exact">{{ generation.estimated_price.display }}</dd>
							</div>
							<div>
								<dt class="text-xs text-gray-500">At most</dt>
								<dd :title="generation.maximum_price.exact">{{ generation.maximum_price.display }}</dd>
							</div>
							<div>
								<dt class="text-xs text-gray-500">Charged</dt>
								<dd v-if="generation.actual_price" class="font-semibold" :title="generation.actual_price.exact">
									{{ generation.actual_price.display }}
								</dd>
								<dd v-else class="text-gray-400">when it finishes</dd>
							</div>
						</dl>

						<p v-if="generation.is_awaiting_confirmation" class="text-sm text-amber-700">
							Pixelforge hasn't confirmed this request yet. We'll keep checking without creating a second
							one. You are only charged if it succeeds.
						</p>

						<p v-if="generation.needs_review" class="text-sm text-amber-700">
							This one was never confirmed as finished, so it needs review and we've stopped checking
							automatically. It isn't marked failed: if Pixelforge reports that it succeeded, it will be
							recorded and charged.
						</p>

						<p v-if="generation.is_retrying" class="text-sm text-amber-700">
							Pixelforge hasn't taken this request yet, for example because it is busy. We'll try again
							automatically.
						</p>

						<p v-if="generation.status === 'failed'" class="text-sm text-red-700">
							{{ failureText(generation) }}
						</p>
					</div>
				</article>
			</div>
		</div>
	</AuthenticatedLayout>
</template>
