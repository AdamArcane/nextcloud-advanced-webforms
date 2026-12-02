<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { PinnedRow, RecentRow } from '../../dashboard/rows.ts'

import { t } from '@nextcloud/l10n'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { fetchPinnedForms, fetchRecentResponses } from '../../api/dashboard.ts'
import { pinnedLink, pinnedSubtitle, recentLink, recentSubtitle } from '../../dashboard/rows.ts'

// One of the Forms widgets on the Dashboard (docs/SCHEMA.md section 26). The rows are plain links with no target, so
// they open in the same tab: the Dashboard's own item list opens every link in a new one.

const props = defineProps<{
	kind: 'recent' | 'pinned'
}>()

/** How often the rows are read again while the Dashboard is open. */
const REFRESH_MS = 60_000

interface Item {
	key: string
	title: string
	subtitle: string
	href: string
}

const items = ref<Item[]>([])
const loaded = ref(false)
const failed = ref(false)
let timer: ReturnType<typeof setInterval> | null = null

const emptyMessage = computed(() => (props.kind === 'recent' ? t('webforms', 'No responses yet') : t('webforms', 'Nothing pinned yet')))

async function load(): Promise<void> {
	try {
		if (props.kind === 'recent') {
			const rows: RecentRow[] = await fetchRecentResponses(10)
			items.value = rows.map((row) => ({ key: 'r' + row.entryId, title: row.title, subtitle: recentSubtitle(row), href: recentLink(row) }))
		} else {
			const rows: PinnedRow[] = await fetchPinnedForms(20)
			items.value = rows.map((row) => ({ key: 'p' + row.formId, title: row.title, subtitle: pinnedSubtitle(row), href: pinnedLink(row) }))
		}
		failed.value = false
	} catch {
		failed.value = true
	} finally {
		loaded.value = true
	}
}

onMounted(() => {
	void load()
	timer = setInterval(() => {
		// A Dashboard in a background tab does not need to ask.
		if (!document.hidden) {
			void load()
		}
	}, REFRESH_MS)
})

onBeforeUnmount(() => {
	if (timer !== null) {
		clearInterval(timer)
	}
})
</script>

<template>
	<div class="af-dw">
		<div v-if="!loaded" class="af-dw__state">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent v-else-if="failed && items.length === 0"
			:name="t('webforms', 'Could not load')"
			:description="t('webforms', 'The list will be tried again shortly.')" />
		<NcEmptyContent v-else-if="items.length === 0" :name="emptyMessage" />
		<ul v-else class="af-dw__list">
			<li v-for="item in items" :key="item.key">
				<a class="af-dw__row" :href="item.href">
					<span class="af-dw__title">{{ item.title }}</span>
					<span class="af-dw__subtitle">{{ item.subtitle }}</span>
				</a>
			</li>
		</ul>
	</div>
</template>

<style scoped>
.af-dw {
	/* The Dashboard gives a script widget no height of its own: keep the rows inside the panel and scroll the rest. */
	max-height: 440px;
	overflow-y: auto;
}

.af-dw__state {
	display: flex;
	justify-content: center;
	padding: 16px;
}

.af-dw__list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.af-dw__row {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
	padding: 8px 12px;
	border-radius: var(--border-radius-large);
	line-height: 1.4;
	color: var(--color-main-text);
	text-decoration: none;
}

.af-dw__row:hover,
.af-dw__row:focus-visible {
	background-color: var(--color-background-hover);
}

.af-dw__title,
.af-dw__subtitle {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.af-dw__title {
	color: var(--color-main-text);
}

.af-dw__subtitle {
	color: var(--color-text-maxcontrast);
}
</style>
