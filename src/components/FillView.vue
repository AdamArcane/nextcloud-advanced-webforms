<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import PublicApp from '../PublicApp.vue'

// Fill in a form without leaving Nextcloud (docs/SCHEMA.md section 26.7). It is the public page's own form,
// loaded through the same public routes as the signed-in person, so the password question, login-only forms, uploads
// and one response per person all behave as they do on the link.

defineProps<{
	formId: number
	/** The form's custom address or link token. Empty while the form has never been published. */
	address: string | null
	/** The person may open the editor. */
	canEdit: boolean
}>()
</script>

<template>
	<NcAppContent class="af-fill">
		<div class="af-fill__bar">
			<NcButton variant="tertiary" :href="'#/f/' + formId + '/responses'">
				{{ t('webforms', 'Responses') }}
			</NcButton>
			<NcButton v-if="canEdit" variant="tertiary" :href="'#/f/' + formId">
				{{ t('webforms', 'Edit form') }}
			</NcButton>
		</div>
		<PublicApp v-if="address" :token="address" in-app />
		<NcEmptyContent v-else
			:name="t('webforms', 'Not published yet')"
			:description="t('webforms', 'This form has no link yet, so it cannot be filled in. Publish it first.')">
			<template v-if="canEdit" #action>
				<NcButton variant="primary" :href="'#/f/' + formId">
					{{ t('webforms', 'Edit form') }}
				</NcButton>
			</template>
		</NcEmptyContent>
	</NcAppContent>
</template>

<style scoped>
.af-fill {
	overflow-y: auto;
}

.af-fill__bar {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	padding: 8px 16px 0;
}
</style>
