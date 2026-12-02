<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { PublicForm } from './types.ts'

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import { onBeforeUnmount, onMounted, ref, useTemplateRef, watchEffect } from 'vue'
import { clearAccess, setAccess } from './access.ts'
import { ApiError, fetchPublicForm, unlockPublicForm } from './api/public.ts'
import { pageBackground } from './design.ts'
import { reportHeight } from './embedded.ts'
import FormPage from './components/render/FormPage.vue'

const props = defineProps<{
	token: string
	/** Shown in a frame on another website: no page background, and the frame is told how tall the form is. */
	embed?: boolean
	/** Shown inside the Forms app (docs/SCHEMA.md section 26.7): Nextcloud's own page, so the form leaves the page alone. */
	inApp?: boolean
}>()

type Problem = 'not_found' | 'closed' | 'login_required' | 'password_required' | 'failed'

const form = ref<PublicForm | null>(null)
const problem = ref<Problem | null>(null)
const closedMessage = ref<string | null>(null)
/** Why the form takes no responses: closed, not open yet, or full. */
const closedReason = ref<'closed' | 'not_open' | 'full'>('closed')

const loginUrl = generateUrl('/login?redirect_url={url}', {
	url: window.location.pathname + window.location.search,
})

/** Where the form opens on its own page, for when it cannot be used inside a frame. */
const fullPageUrl = generateUrl('/apps/webforms/f/{token}', { token: props.token })

const root = useTemplateRef<HTMLElement>('root')
let stopReporting = () => {}

onMounted(() => {
	if (props.embed && root.value) {
		stopReporting = reportHeight(root.value)
	}
	return load()
})

// Nextcloud paints its own background on the page; a form can ask for a plain colour instead.
watchEffect(() => {
	if (props.inApp) {
		return
	}
	const colour = pageBackground(form.value?.definition.settings?.design)
	if (colour) {
		document.body.style.setProperty('background', colour, 'important')
		document.body.style.setProperty('background-image', 'none', 'important')
	} else {
		document.body.style.removeProperty('background')
		document.body.style.removeProperty('background-image')
	}
})
onBeforeUnmount(() => {
	stopReporting()
	if (!props.inApp) {
		document.body.style.removeProperty('background')
		document.body.style.removeProperty('background-image')
	}
})

async function load() {
	try {
		form.value = await fetchPublicForm(props.token)
	} catch (error) {
		if (error instanceof ApiError && error.status === 404) {
			problem.value = 'not_found'
		} else if (error instanceof ApiError && error.status === 410) {
			problem.value = 'closed'
			closedMessage.value = error.serverMessage
			closedReason.value = error.data.reason === 'not_open' || error.data.reason === 'full' ? error.data.reason : 'closed'
		} else if (error instanceof ApiError && error.status === 401) {
			problem.value = 'login_required'
		} else if (error instanceof ApiError && error.status === 403 && error.code === 'password_required') {
			// A proof kept from an earlier visit may have run out, or the password may have changed.
			clearAccess(props.token)
			problem.value = 'password_required'
		} else {
			problem.value = 'failed'
		}
	}
}

const password = ref('')
const unlocking = ref(false)
const passwordError = ref<string | null>(null)

/** Send the password; with the right one the form loads in place of the question. */
async function unlock() {
	if (password.value === '' || unlocking.value) {
		return
	}
	unlocking.value = true
	passwordError.value = null
	try {
		setAccess(props.token, await unlockPublicForm(props.token, password.value))
		password.value = ''
		problem.value = null
		await load()
	} catch (error) {
		if (error instanceof ApiError && error.status === 422) {
			passwordError.value = t('webforms', 'That password is not right.')
		} else if (error instanceof ApiError && error.status === 429) {
			passwordError.value = t('webforms', 'Too many attempts. Wait a minute and try again.')
		} else {
			passwordError.value = t('webforms', 'The password could not be checked. Please try again.')
		}
	} finally {
		unlocking.value = false
	}
}

/** Fetch a fresh fill token without resetting what the person typed. */
async function refreshToken() {
	try {
		const fresh = await fetchPublicForm(props.token)
		if (form.value && fresh.versionId === form.value.versionId) {
			form.value = { ...form.value, fillToken: fresh.fillToken }
		}
	} catch {
		// The person can reload the page; their next submit will show the error.
	}
}
</script>

<template>
	<main ref="root" class="af-public" :class="{ 'af-public--embed': embed, 'af-public--in-app': inApp }">
		<NcLoadingIcon v-if="!form && !problem" :size="44" />

		<NcEmptyContent v-else-if="problem === 'not_found'"
			:name="t('webforms', 'Form not found')"
			:description="t('webforms', 'This link does not lead to an open form.')" />

		<NcEmptyContent v-else-if="problem === 'closed' && closedReason === 'not_open'"
			:name="t('webforms', 'Form not open yet')"
			:description="closedMessage ?? t('webforms', 'This form is not open yet.')" />

		<NcEmptyContent v-else-if="problem === 'closed' && closedReason === 'full'"
			:name="t('webforms', 'Form full')"
			:description="closedMessage ?? t('webforms', 'This form has received the maximum number of responses.')" />

		<NcEmptyContent v-else-if="problem === 'closed'"
			:name="t('webforms', 'Form closed')"
			:description="closedMessage ?? t('webforms', 'This form is no longer accepting responses.')" />

		<form v-else-if="problem === 'password_required'"
			class="af-public__password"
			@submit.prevent="unlock">
			<h2>{{ t('webforms', 'This form is protected') }}</h2>
			<p>{{ t('webforms', 'Enter the password you were given to open it.') }}</p>
			<NcPasswordField v-model="password"
				:label="t('webforms', 'Password')"
				:error="passwordError !== null"
				:helper-text="passwordError ?? ''"
				autocomplete="off"
				maxlength="200" />
			<NcButton variant="primary" type="submit" :disabled="unlocking || password === ''">
				{{ t('webforms', 'Open the form') }}
			</NcButton>
		</form>

		<NcEmptyContent v-else-if="problem === 'login_required' && embed"
			:name="t('webforms', 'Login required')"
			:description="t('webforms', 'This form needs a login, so it cannot be filled in here.')">
			<template #action>
				<a class="button primary"
					:href="fullPageUrl"
					target="_blank"
					rel="noopener">{{ t('webforms', 'Open the form') }}</a>
			</template>
		</NcEmptyContent>

		<NcEmptyContent v-else-if="problem === 'login_required'"
			:name="t('webforms', 'Login required')"
			:description="t('webforms', 'You need to log in to fill in this form.')">
			<template #action>
				<a class="button primary" :href="loginUrl">{{ t('webforms', 'Log in') }}</a>
			</template>
		</NcEmptyContent>

		<NcNoteCard v-else-if="problem" type="error">
			{{ t('webforms', 'The form could not be loaded. Please try again later.') }}
		</NcNoteCard>

		<template v-else-if="form">
			<FormPage :form="form" @refresh-token="refreshToken" />
		</template>
	</main>
</template>

<style scoped>
.af-public {
	box-sizing: border-box;
	width: 100%;
	padding: 24px 16px 48px;
	/* Centre the form column in the page. */
	display: flex;
	flex-direction: column;
	align-items: center;
}

.af-public__password {
	display: flex;
	flex-direction: column;
	gap: 12px;
	width: 100%;
	max-width: 360px;
	margin-top: 10vh;
}

.af-public__password h2,
.af-public__password p {
	margin: 0;
}

/* In a frame the website around it already gives the form its room. */
.af-public--embed {
	padding: 8px;
}

/* Inside the app the page around it has its own padding and scrolls itself. */
.af-public--in-app {
	padding: 16px 16px 48px;
}
</style>
