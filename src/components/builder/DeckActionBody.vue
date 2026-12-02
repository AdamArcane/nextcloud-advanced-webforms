<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { DeckBoard, DeckBoardDetails, DeckBoardList } from '../../api/deck.ts'
import type { DeckAction, DraftDefinition } from '../../types.ts'

import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref, watch } from 'vue'
import { fetchDeckBoard, fetchDeckBoards } from '../../api/deck.ts'
import { dateFields, withAllFields, withPlaceholder, withResponseLink } from '../../builder/actions.ts'
import PlaceholderMenu from './PlaceholderMenu.vue'

/** Deck takes up to this many labels from a form (docs/SCHEMA.md section 25). */
const MAX_LABELS = 10

const props = defineProps<{
	action: DeckAction
	definition: DraftDefinition
}>()

const emit = defineEmits<{
	/** Changes to merge into the action. */
	patch: [changes: Partial<DeckAction>]
}>()

const boards = ref<DeckBoardList | null>(null)
const details = ref<DeckBoardDetails | null>(null)
const loading = ref(true)
const loadingBoard = ref(false)
const failed = ref(false)
const boardFailed = ref(false)

const boardOptions = computed(() => boards.value?.boards ?? [])
const selectedBoard = computed(() => boardOptions.value.find((board) => board.id === props.action.boardId) ?? null)
/** A board is set but the owner may not add cards to it (or it is gone or archived). */
const unusable = computed(() => boards.value !== null && props.action.boardId > 0 && selectedBoard.value === null)

const stackOptions = computed(() => details.value?.stacks ?? [])
const selectedStack = computed(() => stackOptions.value.find((stack) => stack.id === props.action.stackId) ?? null)
const labelOptions = computed(() => details.value?.labels ?? [])
const selectedLabels = computed(() => labelOptions.value.filter((label) => (props.action.labels ?? []).includes(label.id)))
const dueOptions = computed(() => dateFields(props.definition))
const selectedDue = computed(() => dueOptions.value.find((field) => field.id === props.action.due) ?? null)

onMounted(async () => {
	try {
		boards.value = await fetchDeckBoards()
	} catch {
		failed.value = true
	} finally {
		loading.value = false
	}
	await loadBoard()
})

watch(() => props.action.boardId, () => {
	void loadBoard()
})

async function loadBoard(): Promise<void> {
	details.value = null
	boardFailed.value = false
	if (props.action.boardId < 1 || boards.value?.available === false || unusable.value) {
		return
	}
	loadingBoard.value = true
	try {
		details.value = await fetchDeckBoard(props.action.boardId)
	} catch {
		boardFailed.value = true
	} finally {
		loadingBoard.value = false
	}
}

function pickBoard(board: DeckBoard | null): void {
	// Lists and labels belong to a board, so a new board starts without them.
	emit('patch', { boardId: board?.id ?? 0, stackId: 0, labels: undefined })
}

function pickStack(stack: { id: number } | null): void {
	emit('patch', { stackId: stack?.id ?? 0 })
}

function pickLabels(labels: { id: number }[]): void {
	const ids = labels.slice(0, MAX_LABELS).map((label) => label.id)
	emit('patch', { labels: ids.length === 0 ? undefined : ids })
}

function pickDue(field: { id: string } | null): void {
	emit('patch', { due: field?.id })
}

function setDescription(value: string): void {
	emit('patch', { description: value.trim() === '' ? undefined : value })
}

/** What the card description is when none is written: every answer. */
const descriptionValue = computed(() => props.action.description ?? '')
</script>

<template>
	<div class="af-deck">
		<NcNoteCard v-if="failed" type="error">
			{{ t('webforms', 'Could not load your Deck boards. Try again later.') }}
		</NcNoteCard>
		<NcNoteCard v-else-if="!loading && boards?.available === false" type="warning">
			{{ t('webforms', 'The Deck app is not installed or not enabled on this server, so this action cannot run. Ask an administrator to enable it.') }}
		</NcNoteCard>

		<template v-else>
			<NcSelect :model-value="selectedBoard"
				:input-label="t('webforms', 'Board')"
				:placeholder="loading ? t('webforms', 'Loading…') : t('webforms', 'Pick a board')"
				:options="boardOptions"
				:loading="loading"
				label="title"
				:clearable="false"
				@update:model-value="pickBoard" />
			<p v-if="!loading && boardOptions.length === 0" class="af-deck__hint">
				{{ t('webforms', 'You have no Deck boards you can add cards to. Create one in the Deck app first.') }}
			</p>
			<NcNoteCard v-if="unusable" type="warning">
				{{ t('webforms', 'You cannot add cards to the board this action points at (it may have been deleted, archived or unshared). Pick another board.') }}
			</NcNoteCard>
			<NcNoteCard v-if="boardFailed" type="error">
				{{ t('webforms', 'Could not load that board. Try again later.') }}
			</NcNoteCard>

			<NcSelect v-if="action.boardId > 0 && !unusable"
				:model-value="selectedStack"
				:input-label="t('webforms', 'List')"
				:placeholder="loadingBoard ? t('webforms', 'Loading…') : t('webforms', 'Pick the list new cards go in')"
				:options="stackOptions"
				:loading="loadingBoard"
				label="title"
				:clearable="false"
				@update:model-value="pickStack" />
			<p class="af-deck__hint">
				{{ t('webforms', 'Cards are added as you, at the end of the list, so you need to be allowed to edit the board. Each response becomes one card.') }}
			</p>

			<NcTextField :model-value="action.title"
				:label="t('webforms', 'Card title')"
				maxlength="500"
				@update:model-value="(value: string | number) => emit('patch', { title: String(value) })" />
			<PlaceholderMenu :definition="definition" @pick="(id) => emit('patch', { title: withPlaceholder(action.title, id) })" />

			<NcTextArea :model-value="descriptionValue"
				:label="t('webforms', 'Card description (optional)')"
				:placeholder="t('webforms', 'Left empty, the card lists every answer and links to the response.')"
				rows="5"
				@update:model-value="setDescription" />
			<div class="af-deck__inserts">
				<PlaceholderMenu :definition="definition" @pick="(id) => emit('patch', { description: withPlaceholder(descriptionValue, id) })" />
				<NcButton variant="secondary"
					:disabled="descriptionValue.includes('{all_fields}')"
					@click="emit('patch', { description: withAllFields(descriptionValue) })">
					{{ t('webforms', 'Add all answers') }}
				</NcButton>
				<NcButton variant="secondary"
					:disabled="descriptionValue.includes('{response_link}')"
					@click="emit('patch', { description: withResponseLink(descriptionValue) })">
					{{ t('webforms', 'Add link to response') }}
				</NcButton>
			</div>

			<NcSelect v-if="dueOptions.length > 0"
				:model-value="selectedDue"
				:input-label="t('webforms', 'Due date (optional)')"
				:placeholder="t('webforms', 'No due date')"
				:options="dueOptions"
				label="label"
				@update:model-value="pickDue" />

			<NcSelect v-if="action.boardId > 0 && !unusable && labelOptions.length > 0"
				:model-value="selectedLabels"
				:input-label="t('webforms', 'Labels (optional)')"
				:placeholder="t('webforms', 'No labels')"
				:options="labelOptions"
				multiple
				label="title"
				@update:model-value="pickLabels" />
		</template>
	</div>
</template>

<style scoped>
.af-deck {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}

.af-deck__inserts {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline);
}

.af-deck__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
