<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
	sizes: Array,
	qualities: Array,
	defaultSize: String,
	defaultQuality: String,
	maximumPromptCharacters: Number,
	maximumReferenceImages: Number,
});

const form = useForm({
	prompt: '',
	size: props.defaultSize,
	quality: props.defaultQuality,
	reference_images: [],
});

// Pixelforge counts Unicode characters (code points), as PHP's mb_strlen does; a JavaScript
// string's .length counts UTF-16 units instead, so emoji would be counted twice.
const promptCharacters = computed(() => [...form.prompt].length);
const isPromptBlank = computed(() => form.prompt.trim() === '');
const filledReferenceImageCount = computed(() => form.reference_images.filter((url) => url.trim() !== '').length);
const canAddReferenceImage = computed(() => form.reference_images.length < props.maximumReferenceImages);

const estimate = ref(null);
const estimateError = ref('');
const isEstimating = ref(false);
let estimateTimer = null;
let estimateRequest = null;

/**
 * Asks the server for the price of the current choices. The server is the only place prices are
 * worked out, so the page never does money arithmetic in floating point.
 */
async function refreshEstimate() {
	if (estimateRequest !== null) {
		estimateRequest.abort();
	}

	estimateRequest = new AbortController();
	isEstimating.value = true;

	const estimateUrl = route('generations.estimate', {
		prompt_characters: promptCharacters.value,
		size: form.size,
		quality: form.quality,
		reference_images: filledReferenceImageCount.value,
	});

	try {
		const response = await fetch(estimateUrl, {
			headers: { Accept: 'application/json' },
			signal: estimateRequest.signal,
		});
		const body = await response.json();

		if (!response.ok) {
			estimateError.value = body.message ?? 'Could not work out the price.';
			estimate.value = null;
			return;
		}

		estimate.value = body;
		estimateError.value = '';
	} catch (error) {
		if (error.name !== 'AbortError') {
			estimateError.value = 'Could not work out the price.';
		}
	} finally {
		isEstimating.value = false;
	}
}

function scheduleEstimate() {
	clearTimeout(estimateTimer);
	estimateTimer = setTimeout(refreshEstimate, 300);
}

watch([promptCharacters, () => form.size, () => form.quality, filledReferenceImageCount], scheduleEstimate, { immediate: true });

onBeforeUnmount(() => {
	clearTimeout(estimateTimer);

	if (estimateRequest !== null) {
		estimateRequest.abort();
	}
});

function addReferenceImage() {
	form.reference_images.push('');
}

function removeReferenceImage(index) {
	form.reference_images.splice(index, 1);
}

function submit() {
	form.post(route('generations.store'));
}
</script>

<template>
	<Head title="Generate" />

	<AuthenticatedLayout>
		<template #header>
			<h2 class="text-xl font-semibold leading-tight text-gray-800">Generate an image</h2>
		</template>

		<div class="py-12">
			<div class="mx-auto grid max-w-5xl gap-6 sm:px-6 lg:grid-cols-3 lg:px-8">
				<form class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg lg:col-span-2" @submit.prevent="submit">
					<div>
						<InputLabel for="prompt" value="Prompt" />
						<textarea
							id="prompt"
							v-model="form.prompt"
							rows="5"
							:maxlength="maximumPromptCharacters"
							class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
							placeholder="A lighthouse on a cliff at dawn, oil painting"
							required
						/>
						<p class="mt-1 text-xs text-gray-500">{{ promptCharacters }} / {{ maximumPromptCharacters }} characters</p>
						<InputError class="mt-2" :message="form.errors.prompt" />
					</div>

					<div class="grid gap-4 sm:grid-cols-2">
						<div>
							<InputLabel for="size" value="Size" />
							<select
								id="size"
								v-model="form.size"
								class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
							>
								<option v-for="size in sizes" :key="size" :value="size">{{ size }}</option>
							</select>
							<InputError class="mt-2" :message="form.errors.size" />
						</div>

						<div>
							<InputLabel for="quality" value="Quality" />
							<select
								id="quality"
								v-model="form.quality"
								class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
							>
								<option v-for="quality in qualities" :key="quality" :value="quality">{{ quality }}</option>
							</select>
							<InputError class="mt-2" :message="form.errors.quality" />
						</div>
					</div>

					<div>
						<InputLabel value="Reference images (optional)" />
						<p class="text-xs text-gray-500">
							Up to {{ maximumReferenceImages }} image URLs to guide the style. Each adds 765 input image tokens to the price.
						</p>

						<div v-for="(url, index) in form.reference_images" :key="index" class="mt-2 flex gap-2">
							<TextInput v-model="form.reference_images[index]" type="url" class="block w-full" placeholder="https://example.com/style.png" />
							<SecondaryButton type="button" @click="removeReferenceImage(index)">Remove</SecondaryButton>
						</div>
						<InputError class="mt-2" :message="form.errors.reference_images" />
						<InputError
							v-for="(url, index) in form.reference_images"
							:key="'error-' + index"
							class="mt-1"
							:message="form.errors['reference_images.' + index]"
						/>

						<SecondaryButton v-if="canAddReferenceImage" type="button" class="mt-2" @click="addReferenceImage">
							Add a reference image
						</SecondaryButton>
					</div>

					<div class="flex flex-wrap items-center gap-3">
						<PrimaryButton :disabled="form.processing || isPromptBlank">Generate</PrimaryButton>
						<p v-if="isPromptBlank" class="text-sm text-gray-500">Enter a prompt to generate.</p>
					</div>
				</form>

				<aside class="h-fit bg-white p-6 shadow-sm sm:rounded-lg">
					<h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Price</h3>

					<p v-if="estimateError" class="mt-3 text-sm text-red-600">{{ estimateError }}</p>

					<template v-else-if="estimate">
						<p class="mt-3 text-2xl font-semibold text-gray-900" :title="estimate.expected.exact">
							about {{ estimate.expected.display }}
						</p>
						<p class="mt-1 text-sm text-gray-600" :title="estimate.maximum.exact">at most {{ estimate.maximum.display }}</p>

						<p class="mt-4 text-xs leading-relaxed text-gray-500">
							Part of the cost is only known once the image is made: how much the model reasons, and the exact
							count of prompt tokens. You pay the actual cost when it finishes; the maximum assumes the most
							tokens Pixelforge allows for these choices. Failed generations are free.
						</p>

						<dl class="mt-4 space-y-1 text-xs text-gray-500">
							<div class="flex justify-between">
								<dt>Prompt tokens</dt>
								<dd>{{ estimate.tokens.input_text.expected }} (up to {{ estimate.tokens.input_text.maximum }})</dd>
							</div>
							<div class="flex justify-between">
								<dt>Reference image tokens</dt>
								<dd>{{ estimate.tokens.input_image }}</dd>
							</div>
							<div class="flex justify-between">
								<dt>Output tokens</dt>
								<dd>{{ estimate.tokens.output }}</dd>
							</div>
							<div class="flex justify-between">
								<dt>Reasoning tokens</dt>
								<dd>~{{ estimate.tokens.reasoning.expected }} (up to {{ estimate.tokens.reasoning.maximum }})</dd>
							</div>
						</dl>
					</template>

					<p v-else class="mt-3 text-sm text-gray-500">Working out the price…</p>
					<p v-if="isEstimating && estimate" class="mt-2 text-xs text-gray-400">Updating…</p>
				</aside>
			</div>
		</div>
	</AuthenticatedLayout>
</template>
