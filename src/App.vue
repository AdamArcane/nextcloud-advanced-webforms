<!--
  - SPDX-FileCopyrightText: 2026 ArcaneX
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { OwnerForm } from './types.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { createForm, duplicateForm, formExportUrl, importForm, leaveForm, listForms, setFormArchived } from './api/forms.ts'
import { ApiError } from './api/http.ts'
import { DEFAULT_PREFERENCES, fetchUserPolicy, fetchUserPreferences, OPEN_POLICY, saveUserPreferences } from './api/settings.ts'
import type { UserPolicy, UserPreferences } from './api/settings.ts'
import { describeError } from './builder/errors.ts'
import Icon from './components/common/Icon.vue'
import { icons } from './icons.ts'
import { loadNavOpen, saveNavOpen } from './navState.ts'
import BuilderView from './components/builder/BuilderView.vue'
import EntriesView from './components/entries/EntriesView.vue'
import ImportDialog from './components/ImportDialog.vue'
import SaveTemplateDialog from './components/SaveTemplateDialog.vue'
import FillView from './components/FillView.vue'
import FolderDialog from './components/FolderDialog.vue'
import MoveToFolderDialog from './components/MoveToFolderDialog.vue'
import TemplateDialog from './components/TemplateDialog.vue'
import OverviewView from './components/OverviewView.vue'
import SettingsDialog from './components/SettingsDialog.vue'
import { statusText } from './availability.ts'
import { formSections, isShared } from './folders.ts'
import type { FormSection } from './folders.ts'
import { useFolders } from './useFolders.ts'
import { usePins } from './usePins.ts'
import { FORM_STATUS_PUBLISHED } from './types.ts'

const forms = ref<OwnerForm[]>([])
const loading = ref(true)
const loadFailed = ref(false)
const creating = ref(false)
const createFailed = ref(false)
const policy = ref<UserPolicy>(OPEN_POLICY)
const preferences = ref<UserPreferences>({ ...DEFAULT_PREFERENCES })
const preferencesLoaded = ref(false)
const settingsOpen = ref(false)
const importing = ref(false)
const importOpen = ref(false)
const templatesOpen = ref(false)
// Drafts the import dialog made, so closing it can open the one new form.
const importedIds = ref<number[]>([])
const importError = ref<string | null>(null)
const importInput = ref<HTMLInputElement | null>(null)
const route = ref(readHash())
const selectedId = computed(() => route.value.id)
const view = computed(() => route.value.view)
// Archived forms stay out of the main list and have their own section below it.
const activeForms = computed(() => forms.value.filter((form) => form.archivedAt == null))
const archivedForms = computed(() => forms.value.filter((form) => form.archivedAt != null))

/** A Reviewer only reads responses; everyone else may open the editor. */
function canEdit(form: OwnerForm): boolean {
	return form.role !== 'reviewer'
}

const {
	folders, loadFailed: foldersFailed, load: loadFolders, setDashboard: setFolderDashboard, naming, moving, deleting, move: moveForm, pick: pickFolder,
	newFolderForMoving, onSaved: onFolderSaved, confirmDelete: confirmDeleteFolder, dropTarget, dragStart, dragOver, dragLeave, drop, dragEnd,
} = useFolders(forms)
const { pin: pinForm, unpin: unpinForm, move: movePin, canMove: canMovePin } = usePins(forms)

const sections = computed(() => formSections(activeForms.value, folders.value))

function sectionName(section: FormSection): string {
	if (section.folder) {
		return section.folder.name
	}
	return section.kind === 'shared' ? t('webforms', 'Shared with me') : t('webforms', 'My forms')
}

function sectionIcon(section: FormSection): string {
	if (section.folder) {
		return icons.folder
	}
	return section.kind === 'shared' ? icons.share : icons.tabForm
}

function rowTitle(form: OwnerForm): string | undefined {
	const parts: string[] = []
	if (isShared(form)) {
		parts.push(form.role === 'reviewer'
			? t('webforms', 'Shared by {owner}, you can read responses', { owner: form.ownerName ?? form.ownerId ?? '' })
			: t('webforms', 'Shared by {owner}, you can edit', { owner: form.ownerName ?? form.ownerId ?? '' }))
	}
	if (hasNewerDraft(form)) {
		parts.push(t('webforms', 'unpublished changes'))
	}
	return parts.length > 0 ? form.title + ' (' + parts.join('; ') + ')' : undefined
}
// Which sections are open, remembered in this browser. All start open but Archived.
const savedOpen = loadNavOpen()
const archiveOpen = ref(savedOpen.archived === true)
const sectionOpen = reactive<Record<string, boolean>>(Object.fromEntries(Object.entries(savedOpen).filter(([key]) => key !== 'archived')))
watch([sectionOpen, archiveOpen], () => saveNavOpen({ ...sectionOpen, archived: archiveOpen.value }))
const archiveError = ref(false)
const selectedForm = computed(() => forms.value.find((form) => form.id === selectedId.value))
const selectedTitle = computed(() => selectedForm.value?.title ?? '')
// A Reviewer sees the responses wherever the address points: the editor is not theirs. Filling a form in is for
// every role, so that one stays.
const effectiveView = computed<View>(() => (selectedForm.value && !canEdit(selectedForm.value) && view.value !== 'fill' ? 'responses' : view.value))

// The selected form and screen live in the URL hash, so a reload, the back button and a shared link all work.
type View = 'edit' | 'settings' | 'responses' | 'fill'

/** `#/f/<id>`, `#/f/<id>/settings`, `#/f/<id>/fill`, `#/f/<id>/responses`, or one response at `#/f/<id>/responses/<entryId>`. */
function readHash(): { id: number | null, view: View, entryId: number | null } {
	const match = /^#\/f\/(\d+)(?:\/(settings|fill|responses(?:\/(\d+))?))?$/.exec(window.location.hash)
	if (!match) {
		return { id: null, view: 'edit', entryId: null }
	}
	const view: View = match[2] === undefined ? 'edit' : match[2] === 'settings' ? 'settings' : match[2] === 'fill' ? 'fill' : 'responses'
	return { id: Number(match[1]), view, entryId: match[3] === undefined ? null : Number(match[3]) }
}

function onHashChange(): void {
	route.value = readHash()
}

function open(id: number | null): void {
	window.location.hash = id === null ? '' : '/f/' + id
}

/**
 * Where a form in the list opens. A published form with nothing left to publish has no editing
 * waiting, so it opens on its responses, unless the user switched that off in the settings.
 * A typed or shared `#/f/<id>` address still means the editor.
 */
function formHash(form: OwnerForm): string {
	// A Reviewer has no editor to open.
	const settled = !canEdit(form) || (preferences.value.openPublishedOnResponses && form.status === FORM_STATUS_PUBLISHED && form.hasUnpublishedChanges === false)
	return '#/f/' + form.id + (settled ? '/responses' : '')
}

/** Fill the form in without leaving Nextcloud (docs/SCHEMA.md section 26.7). */
function fillIn(form: OwnerForm): void {
	window.location.hash = '/f/' + form.id + '/fill'
}

function openForm(form: OwnerForm): void {
	window.location.hash = formHash(form).slice(1)
}

async function load(): Promise<void> {
	// Together, so the forms do not show in one place and then jump into their folders.
	const foldersLoaded = loadFolders()
	try {
		const list = await listForms()
		await foldersLoaded
		forms.value = list
		loadFailed.value = false
	} catch {
		loadFailed.value = true
	} finally {
		loading.value = false
	}
}

// A touch screen has no hover, and Nextcloud only shows a row's three dot menu on hover, so on a
// phone the menu would stay invisible. Show it on every row there.
const touchQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(hover: none)') : null
const touchScreen = ref(touchQuery?.matches ?? false)
const onTouchChange = (event: MediaQueryListEvent) => {
	touchScreen.value = event.matches
}

onMounted(() => {
	touchQuery?.addEventListener('change', onTouchChange)
	window.addEventListener('hashchange', onHashChange)
	void fetchUserPolicy().then((loadedPolicy) => {
		policy.value = loadedPolicy
	})
	void fetchUserPreferences().then((loadedPreferences) => {
		preferences.value = loadedPreferences
		preferencesLoaded.value = true
	})
	void load()
})

onBeforeUnmount(() => {
	window.removeEventListener('hashchange', onHashChange)
	touchQuery?.removeEventListener('change', onTouchChange)
})

/**
 * Change some preferences: shown at once, saved in the background, and put back if the server says no.
 * Only the preferences that were changed are touched, so two quick changes cannot undo each other.
 */
async function savePreference(patch: Partial<UserPreferences>): Promise<void> {
	const keys = Object.keys(patch) as (keyof UserPreferences)[]
	const pick = (from: UserPreferences): Partial<UserPreferences> => Object.fromEntries(keys.map((key) => [key, from[key]]))
	const previous = pick(preferences.value)
	preferences.value = { ...preferences.value, ...patch }
	try {
		preferences.value = { ...preferences.value, ...pick(await saveUserPreferences(patch)) }
	} catch {
		preferences.value = { ...preferences.value, ...previous }
		showError(t('webforms', 'Could not save the setting.'))
	}
}

async function create(): Promise<void> {
	creating.value = true
	createFailed.value = false
	try {
		const form = await createForm(t('webforms', 'Untitled form'))
		forms.value = [form, ...forms.value]
		open(form.id)
	} catch {
		createFailed.value = true
	} finally {
		creating.value = false
	}
}

/** A form made from a template, opened at once so it can be renamed. */
function onCreatedFromTemplate(form: OwnerForm): void {
	forms.value = [form, ...forms.value]
	open(form.id)
}

// A form file is a few hundred KB at most (the server caps a definition at 512 KB), so anything bigger is not one.
const MAX_IMPORT_BYTES = 1024 * 1024

async function onCoreImported(ids: number[]): Promise<void> {
	importedIds.value = ids
	await load()
}

function onImportOpen(value: boolean): void {
	importOpen.value = value
	if (!value && importedIds.value.length === 1) {
		open(importedIds.value[0]!)
	}
	if (!value) {
		importedIds.value = []
	}
}

function pickImportFile(): void {
	importError.value = null
	importInput.value?.click()
}

async function onImportFile(event: Event): Promise<void> {
	const input = event.target as HTMLInputElement
	const file = input.files?.[0]
	// Cleared so picking the same file again still fires a change.
	input.value = ''
	if (!file) {
		return
	}
	importing.value = true
	importError.value = null
	try {
		if (file.size > MAX_IMPORT_BYTES) {
			throw new ApiError(0, 'too_large')
		}
		let pkg: unknown
		try {
			pkg = JSON.parse(await file.text())
		} catch {
			throw new ApiError(0, 'import_not_a_form')
		}
		const { form } = await importForm(pkg)
		forms.value = [form, ...forms.value]
		open(form.id)
	} catch (error) {
		const first = error instanceof ApiError ? (error.errors[0]?.code ?? error.code) : 'failed'
		importError.value = first === 'failed' || first === 'network'
			? t('webforms', 'Could not import the form.')
			: describeError(first)
	} finally {
		importing.value = false
	}
}

/** The owner looked at a form's responses, so none of them is new any more. */
function onResponsesSeen(id: number): void {
	forms.value = forms.value.map((form) => (form.id === id ? { ...form, newCount: 0 } : form))
}

/** Keep the list in step with edits made in the builder (title, status). */
function onChanged(form: OwnerForm): void {
	forms.value = forms.value.map((existing) => (existing.id === form.id ? { ...existing, ...form } : existing))
}

function onDeleted(): void {
	forms.value = forms.value.filter((form) => form.id !== selectedId.value)
	open(null)
}

const leaving = ref<OwnerForm | null>(null)
const leaveFailed = ref(false)

async function confirmLeave(): Promise<void> {
	const form = leaving.value
	leaving.value = null
	if (!form) {
		return
	}
	leaveFailed.value = false
	try {
		await leaveForm(form.id)
		forms.value = forms.value.filter((one) => one.id !== form.id)
		if (selectedId.value === form.id) {
			open(null)
		}
	} catch {
		leaveFailed.value = true
	}
}

const duplicateFailed = ref(false)

/** A new draft with the same content, opened at once so it can be renamed. */
async function duplicate(form: OwnerForm): Promise<void> {
	duplicateFailed.value = false
	try {
		const { form: copy } = await duplicateForm(form.id, t('webforms', 'Copy of {title}', { title: form.title }))
		forms.value = [copy, ...forms.value]
		open(copy.id)
		// A copy stays beside the form it was made from.
		if (form.folderId != null) {
			await moveForm(copy.id, form.folderId)
		}
	} catch {
		duplicateFailed.value = true
	}
}


/** Keeps the draft as one of the person's own templates; it then shows under "My templates" in New form. */
// The form being kept as a template, which opens the dialog asking for its name and description.
const templateSource = ref<OwnerForm | null>(null)
const saveTemplateOpen = ref(false)

function saveTemplate(form: OwnerForm): void {
	templateSource.value = form
	saveTemplateOpen.value = true
}

function onTemplateSaved(): void {
	showSuccess(t('webforms', 'Saved as a template.'))
}

async function toggleArchived(form: OwnerForm): Promise<void> {
	archiveError.value = false
	try {
		const next = await setFormArchived(form.id, form.archivedAt == null)
		onChanged(next)
	} catch {
		archiveError.value = true
	}
}

/** A published form whose draft has moved on. A form that was never published is simply a draft. */
function hasNewerDraft(form: OwnerForm): boolean {
	return form.latestVersionId !== null && form.hasUnpublishedChanges === true
}

</script>

<template>
	<NcContent app-name="webforms">
		<NcAppNavigation :aria-label="t('webforms', 'Forms')">
			<template #list>
				<NcAppNavigationNew :text="t('webforms', 'New form')"
					:disabled="creating || !policy.canCreate"
					@click="templatesOpen = true">
					<template #icon>
						<NcLoadingIcon v-if="creating" :size="20" />
						<span v-else aria-hidden="true" class="af-new-plus">+</span>
					</template>
				</NcAppNavigationNew>
				<NcAppNavigationList v-for="section in sections" :key="section.key">
					<!-- The whole heading opens and closes the section, not only the caret. A form dragged onto it
					     moves there; onto My forms or Shared with me it leaves its folder. -->
					<NcAppNavigationItem :open="sectionOpen[section.key] !== false"
						:name="sectionName(section)"
						:class="{ 'af-nav--drop': dropTarget === section.key }"
						:allow-collapse="true"
						:counter-number="section.forms.length"
						:details="section.folder?.dashboard === false ? t('webforms', 'Off dashboard') : undefined"
						:force-display-actions="section.folder !== null && touchScreen"
						@click="sectionOpen[section.key] = sectionOpen[section.key] === false"
						@update:open="(value: boolean) => { sectionOpen[section.key] = value }"
						@dragover="(event: DragEvent) => dragOver(event, section.key)"
						@dragleave="dragLeave"
						@drop="(event: DragEvent) => drop(event, section.folder?.id ?? null)">
						<template #icon>
							<Icon :path="sectionIcon(section)" />
						</template>
						<template v-if="section.folder" #actions>
							<NcActionButton close-after-click @click="naming = { folder: section.folder, thenMove: null }">
								<template #icon>
									<Icon :path="icons.edit" :inline="false" />
								</template>
								{{ t('webforms', 'Rename') }}
							</NcActionButton>
							<NcActionButton close-after-click @click="setFolderDashboard(section.folder, section.folder.dashboard === false)">
								<template #icon>
									<Icon :path="section.folder.dashboard === false ? icons.showOnDashboard : icons.hideFromDashboard" :inline="false" />
								</template>
								{{ section.folder.dashboard === false ? t('webforms', 'Show on dashboard') : t('webforms', 'Hide from dashboard') }}
							</NcActionButton>
							<NcActionButton close-after-click @click="deleting = section.folder">
								<template #icon>
									<Icon :path="icons.delete" :inline="false" />
								</template>
								{{ t('webforms', 'Delete folder') }}
							</NcActionButton>
						</template>
					<NcAppNavigationItem v-for="form in section.forms"
						:key="form.id"
						:name="form.title"
						:active="form.id === selectedId"
						:href="formHash(form)"
						:details="statusText(form)"
						:force-display-actions="touchScreen"
						:class="{ 'af-nav--newer': hasNewerDraft(form) }"
						:title="rowTitle(form)"
						:aria-description="hasNewerDraft(form) ? t('webforms', 'The draft has changes that are not published yet') : undefined"
						@click="openForm(form)"
						@dragstart="(event: DragEvent) => dragStart(event, form)"
						@dragend="dragEnd">
						<template v-if="(form.newCount ?? 0) > 0" #counter>
							<NcCounterBubble :count="form.newCount ?? 0"
								type="highlighted"
								:title="n('webforms', '%n new response', '%n new responses', form.newCount ?? 0)"
								:aria-label="n('webforms', '%n new response', '%n new responses', form.newCount ?? 0)" />
						</template>
						<template #actions>
							<NcActionButton v-if="form.status === FORM_STATUS_PUBLISHED" close-after-click @click="fillIn(form)">
								<template #icon>
									<Icon :path="icons.fillIn" :inline="false" />
								</template>
								{{ t('webforms', 'Fill in') }}
							</NcActionButton>
							<NcActionButton close-after-click @click="moving = form">
								<template #icon>
									<Icon :path="icons.moveToFolder" :inline="false" />
								</template>
								{{ t('webforms', 'Move to folder') }}
							</NcActionButton>
							<template v-if="form.pin == null">
								<NcActionButton close-after-click @click="pinForm(form, 'responses')">
									<template #icon>
										<Icon :path="icons.pin" :inline="false" />
									</template>
									{{ t('webforms', 'Pin to Dashboard') }}
								</NcActionButton>
								<NcActionButton close-after-click @click="pinForm(form, 'form')">
									<template #icon>
										<Icon :path="icons.pin" :inline="false" />
									</template>
									{{ t('webforms', 'Pin to Dashboard as quick entry') }}
								</NcActionButton>
							</template>
							<template v-else>
								<NcActionButton close-after-click @click="unpinForm(form)">
									<template #icon>
										<Icon :path="icons.unpin" :inline="false" />
									</template>
									{{ t('webforms', 'Unpin from Dashboard') }}
								</NcActionButton>
								<NcActionButton close-after-click @click="pinForm(form, form.pin.target === 'form' ? 'responses' : 'form')">
									<template #icon>
										<Icon :path="icons.pin" :inline="false" />
									</template>
									{{ form.pin.target === 'form' ? t('webforms', 'Pin opens the responses') : t('webforms', 'Pin opens the form') }}
								</NcActionButton>
								<NcActionButton v-if="canMovePin(form, -1)" close-after-click @click="movePin(form, -1)">
									<template #icon>
										<Icon :path="icons.arrowUp" :inline="false" />
									</template>
									{{ t('webforms', 'Move pin up') }}
								</NcActionButton>
								<NcActionButton v-if="canMovePin(form, 1)" close-after-click @click="movePin(form, 1)">
									<template #icon>
										<Icon :path="icons.arrowDown" :inline="false" />
									</template>
									{{ t('webforms', 'Move pin down') }}
								</NcActionButton>
							</template>
							<NcActionLink v-if="canEdit(form)"
								:href="formExportUrl(form.id, 'draft')"
								:download="''"
								close-after-click>
								<template #icon>
									<Icon :path="icons.download" :inline="false" />
								</template>
								{{ t('webforms', 'Export draft') }}
							</NcActionLink>
							<NcActionLink v-if="canEdit(form) && form.latestVersionId !== null"
								:href="formExportUrl(form.id, 'published')"
								:download="''"
								close-after-click>
								<template #icon>
									<Icon :path="icons.download" :inline="false" />
								</template>
								{{ t('webforms', 'Export published version') }}
							</NcActionLink>
							<NcActionButton v-if="canEdit(form)" :disabled="!policy.canCreate" close-after-click @click="duplicate(form)">
								<template #icon>
									<Icon :path="icons.copy" :inline="false" />
								</template>
								{{ t('webforms', 'Duplicate') }}
							</NcActionButton>
							<NcActionButton v-if="canEdit(form)" :disabled="!policy.canCreate" close-after-click @click="saveTemplate(form)">
								<template #icon>
									<Icon :path="icons.template" :inline="false" />
								</template>
								{{ t('webforms', 'Save as template') }}
							</NcActionButton>
							<NcActionButton v-if="canEdit(form)" close-after-click @click="toggleArchived(form)">
								<template #icon>
									<Icon :path="icons.archive" :inline="false" />
								</template>
								{{ t('webforms', 'Archive') }}
							</NcActionButton>
							<NcActionButton v-if="form.canLeave" close-after-click @click="leaving = form">
								<template #icon>
									<Icon :path="icons.close" :inline="false" />
								</template>
								{{ t('webforms', 'Leave this form') }}
							</NcActionButton>
						</template>
					</NcAppNavigationItem>
					</NcAppNavigationItem>
				</NcAppNavigationList>
				<NcAppNavigationList v-if="archivedForms.length > 0">
					<NcAppNavigationItem v-model:open="archiveOpen"
						:name="t('webforms', 'Archived')"
						@click="archiveOpen = !archiveOpen"
						:allow-collapse="true"
						:counter-number="archivedForms.length"
						:force-display-actions="false">
						<template #icon>
							<Icon :path="icons.archive" />
						</template>
						<NcAppNavigationItem v-for="form in archivedForms"
							:key="form.id"
							:name="form.title"
							:active="form.id === selectedId"
							:href="formHash(form)"
							:force-display-actions="touchScreen"
							@click="openForm(form)">
							<template v-if="canEdit(form)" #actions>
								<NcActionButton close-after-click @click="toggleArchived(form)">
									<template #icon>
										<Icon :path="icons.restore" :inline="false" />
									</template>
									{{ t('webforms', 'Restore') }}
								</NcActionButton>
								<NcActionLink :href="formExportUrl(form.id, 'draft')"
									:download="''"
									close-after-click>
									<template #icon>
										<Icon :path="icons.download" :inline="false" />
									</template>
									{{ t('webforms', 'Export draft') }}
								</NcActionLink>
							</template>
						</NcAppNavigationItem>
					</NcAppNavigationItem>
				</NcAppNavigationList>
				<input ref="importInput"
					type="file"
					accept=".json,application/json"
					class="af-hidden-input"
					tabindex="-1"
					aria-hidden="true"
					@change="onImportFile">
				<NcNoteCard v-if="importError" type="error">
					{{ importError }}
				</NcNoteCard>
				<NcNoteCard v-if="loadFailed" type="error">
					{{ t('webforms', 'Could not load your forms.') }}
					<NcButton variant="tertiary" @click="load">
						{{ t('webforms', 'Try again') }}
					</NcButton>
				</NcNoteCard>
				<NcNoteCard v-if="foldersFailed" type="error">
					{{ t('webforms', 'Could not load your folders.') }}
					<NcButton variant="tertiary" @click="loadFolders">
						{{ t('webforms', 'Try again') }}
					</NcButton>
				</NcNoteCard>
				<NcNoteCard v-if="leaveFailed" type="error">
					{{ t('webforms', 'Could not leave the form.') }}
				</NcNoteCard>
				<NcNoteCard v-if="duplicateFailed" type="error">
					{{ t('webforms', 'Could not duplicate the form.') }}
				</NcNoteCard>
				<NcNoteCard v-if="archiveError" type="error">
					{{ t('webforms', 'Could not change the archive state. Try again.') }}
				</NcNoteCard>
				<NcNoteCard v-if="!policy.canCreate" type="info">
					{{ t('webforms', 'You cannot create forms on this server. Ask an administrator to add you to a group that can.') }}
				</NcNoteCard>
				<NcNoteCard v-if="createFailed" type="error">
					{{ t('webforms', 'Could not create the form.') }}
				</NcNoteCard>
			</template>
			<template #footer>
				<ul class="app-navigation-entry__settings">
					<NcAppNavigationItem :name="t('webforms', 'New folder')" @click="naming = { folder: null, thenMove: null }">
						<template #icon>
							<Icon :path="icons.newFolder" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem :name="t('webforms', 'Import form')"
						:disabled="importing || !policy.canCreate"
						@click="importOpen = true">
						<template #icon>
							<NcLoadingIcon v-if="importing" :size="20" />
							<Icon v-else :path="icons.import" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem :name="t('webforms', 'Settings')" @click="settingsOpen = true">
						<template #icon>
							<Icon :path="icons.settings" />
						</template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>

		<FolderDialog v-if="naming"
			:open="true"
			:folder="naming.folder"
			@saved="onFolderSaved"
			@update:open="(value: boolean) => { if (!value) naming = null }" />
		<MoveToFolderDialog v-if="moving"
			:form="moving"
			:folders="folders"
			@close="moving = null"
			@pick="pickFolder"
			@new-folder="newFolderForMoving" />
		<NcDialog v-if="deleting"
			:name="t('webforms', 'Delete this folder?')"
			:message="t('webforms', 'The forms in {name} are not deleted. They are listed outside any folder again.', { name: deleting.name })"
			:buttons="[
				{ label: t('webforms', 'Cancel'), variant: 'tertiary', callback: () => { deleting = null } },
				{ label: t('webforms', 'Delete folder'), variant: 'error', callback: confirmDeleteFolder },
			]"
			@closing="deleting = null" />

		<SaveTemplateDialog v-model:open="saveTemplateOpen"
			:form="templateSource"
			@saved="onTemplateSaved" />
		<TemplateDialog v-model:open="templatesOpen"
			:can-create="policy.canCreate"
			@blank="create"
			@created="onCreatedFromTemplate" />
		<ImportDialog :open="importOpen"
			@update:open="onImportOpen"
			@pick-file="pickImportFile"
			@imported="onCoreImported" />

		<SettingsDialog v-model:open="settingsOpen"
			:preferences="preferences"
			:loaded="preferencesLoaded"
			@change="savePreference" />

		<NcAppContent v-if="selectedId !== null && loading">
			<div class="af-home">
				<NcLoadingIcon :size="44" />
			</div>
		</NcAppContent>

		<FillView v-else-if="selectedId !== null && effectiveView === 'fill'"
			:key="'fill-' + selectedId"
			:form-id="selectedId"
			:address="selectedForm?.slug || selectedForm?.publicToken || null"
			:can-edit="selectedForm ? canEdit(selectedForm) : false" />

		<template v-else-if="selectedId !== null && effectiveView === 'responses'">
			<!-- Waits for the preferences, so the responses do not open one way and switch to the other. -->
			<EntriesView v-if="preferencesLoaded"
				:key="'responses-' + selectedId"
				:form-id="selectedId"
				:title="selectedTitle"
				:entry-id="route.entryId"
				:statuses="policy.statuses"
				:responses-view="preferences.responsesView"
				:responses-summary="preferences.responsesSummary"
				:role="selectedForm?.role ?? 'owner'"
				:address="selectedForm?.slug || selectedForm?.publicToken || null"
				:waitlist="{ enabled: selectedForm?.availability?.waitsWhenFull === true, count: selectedForm?.availability?.waitlisted ?? 0 }"
				@preference="savePreference"
				@seen="onResponsesSeen(selectedId)" />
		</template>

		<BuilderView v-else-if="selectedId !== null"
			:key="selectedId"
			:form-id="selectedId"
			:view="effectiveView === 'settings' ? 'settings' : 'edit'"
			@changed="onChanged"
			@deleted="onDeleted" />

		<NcAppContent v-else>
			<div class="af-home">
				<NcLoadingIcon v-if="loading" :size="44" />
				<NcEmptyContent v-else-if="forms.length === 0"
					:name="t('webforms', 'Create your first form')"
					:description="t('webforms', 'Build forms with conditional fields and flexible layouts. Responses stay on your server.')">
					<template #action>
						<NcButton variant="primary" :disabled="creating" @click="templatesOpen = true">
							{{ t('webforms', 'New form') }}
						</NcButton>
					</template>
				</NcEmptyContent>
				<OverviewView v-else
					:forms="forms"
					:can-create="policy.canCreate"
					:creating="creating"
					@create="templatesOpen = true" />
			</div>
		</NcAppContent>

		<NcDialog v-if="leaving"
			:name="t('webforms', 'Leave this form?')"
			:message="t('webforms', 'You will no longer see {title} or its responses. The owner can share it with you again.', { title: leaving.title })"
			:buttons="[
				{ label: t('webforms', 'Cancel'), variant: 'tertiary', callback: () => { leaving = null } },
				{ label: t('webforms', 'Leave form'), variant: 'error', callback: confirmLeave },
			]"
			@closing="leaving = null" />
	</NcContent>
</template>

<style scoped>
/* A dot straight after the title, so it does not move when the row's menu appears on hover. */
.af-nav--newer :deep(.app-navigation-entry__name)::after {
	content: '';
	display: inline-block;
	width: 8px;
	height: 8px;
	margin-inline-start: 6px;
	border-radius: 50%;
	background: var(--color-warning, #eca700);
	vertical-align: middle;
}

.af-nav--drop {
	border-radius: var(--border-radius-element, var(--border-radius-large));
	outline: 2px dashed var(--color-primary-element);
	outline-offset: -2px;
}

.af-home {
	display: flex;
	align-items: center;
	justify-content: center;
	height: 100%;
}

.af-hidden-input {
	display: none;
}

.af-new-plus {
	font-size: 22px;
	line-height: 1;
}
</style>
