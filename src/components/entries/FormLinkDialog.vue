<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, ref } from 'vue'
import { publicFormUrl } from '../../api/forms.ts'
import { copyText } from '../../share/clipboard.ts'
import { qrSvg } from '../../share/qr.ts'

// Where the form is, read only (docs/SCHEMA.md section 22.1). A Reviewer cannot change how it is shared, so this
// is only the address and its QR code.

const props = defineProps<{
	open: boolean
	/** The form's custom address, or its link token. */
	address: string
}>()

const emit = defineEmits<{
	'update:open': [open: boolean]
}>()

const link = computed(() => publicFormUrl(props.address))
const qrImage = computed(() => 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(qrSvg(link.value)))
const copied = ref(false)

async function copy(): Promise<void> {
	await copyText(link.value)
	copied.value = true
	setTimeout(() => {
		copied.value = false
	}, 2000)
}
</script>

<template>
	<NcDialog :open="open"
		:name="t('webforms', 'Link to the form')"
		size="small"
		@update:open="(value: boolean) => emit('update:open', value)">
		<div class="af-link">
			<NcTextField :model-value="link"
				:label="t('webforms', 'Address')"
				readonly
				@focus="($event.target as HTMLInputElement).select()" />
			<NcButton variant="secondary" @click="copy">
				{{ copied ? t('webforms', 'Copied') : t('webforms', 'Copy link') }}
			</NcButton>
			<img class="af-link__qr" :src="qrImage" :alt="t('webforms', 'QR code of the form link')">
		</div>
	</NcDialog>
</template>

<style scoped>
.af-link {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
}

.af-link :deep(.input-field) {
	width: 100%;
}

.af-link__qr {
	width: 200px;
	height: 200px;
	align-self: center;
}
</style>
