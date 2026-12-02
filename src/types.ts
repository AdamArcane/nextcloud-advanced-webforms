/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { LayoutPage } from './layout/visibleLayout.ts'
import type { Condition, Rule } from './rules/types.ts'

/** Where a field's label sits (docs/SCHEMA.md 4.2). */
export type LabelPosition = 'above' | 'inline' | 'hidden'

export interface FieldOption {
	value: string
	label: string
}

/** A field in a form definition (docs/SCHEMA.md section 4). Type alias, so it also fits the rule engine's index-signature type. */
export type FormField = {
	type: string
	label?: string
	description?: string
	required?: boolean
	defaultValue?: unknown
	/** Older flag, the same as `labelPosition: 'hidden'`. */
	hideLabel?: boolean
	labelPosition?: LabelPosition
	placeholder?: string
	minLength?: number
	maxLength?: number
	/** Rows shown by a textarea (2 to 20). */
	rows?: number
	/**
	 * A number for `number` fields; `YYYY-MM-DD` for `date`; `HH:MM` for `time`; `YYYY-MM-DDTHH:MM` for
	 * `datetime`. A `rating` has only `max` (3 to 10 stars), a `scale` runs from `min` (0 or 1) to `max`.
	 */
	min?: number | string
	max?: number | string
	/** Text shown before or after a number input, such as a currency sign or a unit. */
	prefix?: string
	suffix?: string
	/** Columns used to lay out radio buttons or checkboxes (1 to 4). */
	columns?: number
	/** A single choice that is a yes or no question: it answers true or false (docs/SCHEMA.md 4.11). */
	boolean?: boolean
	/** Line style of a divider. Default solid. */
	style?: 'solid' | 'dashed' | 'dotted'
	step?: number
	/** What the two ends of a `scale` mean, such as "Not likely" and "Very likely". */
	minLabel?: string
	maxLabel?: string
	options?: FieldOption[]
	/** A matrix: the rows to answer, one per question. Its `options` are the columns (docs/SCHEMA.md 4.10). */
	questions?: FieldOption[]
	/** A date range: the fewest and the most whole days from the first date to the last (0 allows one day). */
	minDays?: number
	maxDays?: number
	/** A matrix: tick several columns in a row instead of one. */
	multiple?: boolean
	/** A name or an address: which parts to ask for (docs/SCHEMA.md 4.10). */
	parts?: string[]
	minSelected?: number
	maxSelected?: number
	text?: string
	level?: number
	/** An image block: an `https://` address or a path in the owner's Files (docs/SCHEMA.md 4.9). */
	src?: string
	/** What the picture shows, for people who cannot see it. Empty for decoration. */
	alt?: string
	/** The most room an image takes, as a percentage of its cell: 25, 50, 75 or 100 (default). */
	width?: number
	/** Text alignment of a heading or paragraph. Default `start`. */
	align?: 'start' | 'center' | 'end'
	/** Upload fields (docs/SCHEMA.md 4.6). */
	maxFiles?: number
	maxSizeMb?: number
	/** Groups (`images`, `documents`, `archives`, `audio`, `video`) and extra extensions like `.dwg`. */
	accept?: string[]
	audience?: 'anyone' | 'login'
	storage?: 'files' | 'app'
	/** Folder in the owner's Files. Never sent to respondents. */
	folder?: string
}

/** One uploaded file as stored in a response. `ref` and `storage` stay on the server for respondents and receivers. */
export interface StoredFile {
	name: string
	size: number
	mime: string
	storage: 'files' | 'app'
	ref: string
}

/** How the public page looks (docs/SCHEMA.md 3). Every key is optional; unset means the default. */
export interface FormDesign {
	/** Width of the form column. Default `standard`. */
	width?: 'narrow' | 'standard' | 'wide'
	/** Put the form on a card (default) or straight on the page. */
	card?: boolean
	/** `default` keeps Nextcloud's own page background. */
	background?: 'default' | 'plain' | 'color'
	/** `#rrggbb`, used when `background` is `color`. */
	backgroundColor?: string
	/** `#rrggbb`, used for highlights and, unless `buttonColor` is set, buttons. */
	accentColor?: string
	/** `#rrggbb` for the final submit button only. Defaults to the accent colour. */
	buttonColor?: string
	/** Where the buttons under the form sit. `justify` makes them fill the row. Default `left`. */
	submitAlign?: 'left' | 'center' | 'right' | 'justify'
	/** The progress indicator above a form with several pages. Default `bar`. */
	progress?: 'bar' | 'steps' | 'none'
	/** The line of text with the indicator: step number, page name, or percent. Default `step`. */
	progressLabel?: 'step' | 'title' | 'percent' | 'none'
	/** `#rrggbb` for the progress bar or steps. Defaults to the accent colour. */
	progressColor?: string
}

export interface FormSettings {
	design?: FormDesign
	submitLabel?: string
	labelPosition?: LabelPosition
	requireLogin?: boolean
	allowMultipleSubmissions?: boolean
	/** Leave out the asterisk after required labels. Screen readers are still told. Default false. */
	hideRequiredIndicator?: boolean
	/** Leave the title out of the public page. It stays there for screen readers. Default false. */
	hideTitle?: boolean
	/** False stops the address from filling fields by their id (docs/SCHEMA.md 4.7). Default true. */
	prefill?: boolean
	/** Keep a respondent's unsent answers in their own browser (docs/SCHEMA.md 21). Default false. */
	saveProgress?: boolean
	/** Add a step after the last page that lists the answers before sending (docs/SCHEMA.md 5.2). Default false. */
	reviewStep?: boolean
	/** The heading of that step. Default "Review your answers". */
	reviewTitle?: string
	/** Ask anonymous respondents to pass the server's spam check. Default true; false turns it off for this form. */
	captcha?: boolean
	closedMessage?: string
	/** The form takes at most this many responses. Left out for no limit. */
	maxResponses?: number
	/** Tell respondents how many more responses the form takes. Only with `maxResponses`. */
	showRemaining?: boolean
	/** Unix seconds. The form takes responses from this moment. */
	opensAt?: number
	/** Unix seconds. The form takes responses until this moment. */
	closesAt?: number
	/** Shown before `opensAt`. */
	notOpenMessage?: string
	/** Shown when the form has `maxResponses` responses. */
	fullMessage?: string
	/** `waitlist` keeps taking responses once the limit is reached, on a waiting list. Default `close`. Needs `maxResponses`. */
	whenFull?: 'close' | 'waitlist'
	/** Shown to a respondent who joins the waiting list. */
	waitlistMessage?: string
}

/** The public view of a definition: `actions` is never sent to respondents. */
export interface PublicDefinition {
	schemaVersion: number
	title: string
	description?: string | null
	settings?: FormSettings
	fields: Record<string, FormField>
	pages: LayoutPage[]
	rules?: Rule[]
}

export interface PublicForm {
	token: string
	versionId: number
	fillToken: string
	definition: PublicDefinition
	/** Whether the visitor has a Nextcloud session. Upload fields can be limited to signed-in users. */
	signedIn?: boolean
	/** The server's largest single upload in bytes. */
	uploadLimit?: number
	/** The spam check to show, or null when this respondent does not need one. */
	captcha?: CaptchaConfig | null
	/** How many more responses the form takes, when it is set to show that. */
	remaining?: number | null
	/** A notice for a form that is full and keeps a waiting list: a response sent now joins it. Null otherwise. */
	waitlisting?: string | null
}

export interface CaptchaConfig {
	provider: 'builtin' | 'turnstile' | 'hcaptcha'
	/** Public key of the provider; empty for the built-in check. */
	siteKey: string
}

export interface SubmitResult {
	message: string | null
	redirect: string | null
	/** The response joined the waiting list. */
	waitlisted?: boolean
}

export interface FieldError {
	field?: string
	code: string
}

export type ActionType = 'message' | 'redirect' | 'email' | 'webhook' | 'tables' | 'files' | 'deck'

interface ActionBase {
	/** Stable id, unique in the form. */
	id: string
	/** Only run when this holds for the submitted answers (docs/SCHEMA.md 7.1). */
	when?: Condition
}

export interface MessageAction extends ActionBase {
	type: 'message'
	text: string
}

export interface RedirectAction extends ActionBase {
	type: 'redirect'
	url: string
}

/** Where an email address comes from: fixed, an email field, the owner's account or the signed-in respondent's. */
export type EmailAddressSource = string | { field: string } | { owner: true } | { respondent: true }

export interface EmailAction extends ActionBase {
	type: 'email'
	/**
	 * A fixed address, the answer to an email field, the form owner's account email, or the
	 * signed-in respondent's account email. The last two are looked up when the email is sent.
	 */
	to: EmailAddressSource
	/** Where replies go, written like `to`. Left out, replies go to the server's sender address. */
	replyTo?: EmailAddressSource
	/** The name the mail is sent under. Left out, the server's default. The sender address never changes. */
	fromName?: string
	subject: string
	body: string
}

export interface WebhookAction extends ActionBase {
	type: 'webhook'
	url: string
	/** Names the signing secret kept on the server. The secret itself is never in the definition. */
	secretRef?: string
}

export interface TablesAction extends ActionBase {
	type: 'tables'
	/** The Nextcloud Tables table that gets a row for each response. 0 until one is picked. */
	tableId: number
	/** Column id to source: a field id, or `@submitted`, `@respondent`, `@entry` (docs/SCHEMA.md section 15). */
	map: Record<string, string>
}

export interface FilesAction extends ActionBase {
	type: 'files'
	/** A `.csv` file in the owner's Files, relative to their home, that gets a line per response (docs/SCHEMA.md section 19). */
	path: string
}

export interface DeckAction extends ActionBase {
	type: 'deck'
	/** The Deck board and list that get a card for each response. 0 until picked (docs/SCHEMA.md section 25). */
	boardId: number
	stackId: number
	/** One line of text with `{field_id}` placeholders. */
	title: string
	/** Text with placeholders and `{all_fields}`. Left out, it is every answer. */
	description?: string
	/** The id of a date or date and time field that becomes the card's due date. */
	due?: string
	/** Labels of the board, by Deck's id. */
	labels?: number[]
}

export type FormAction = MessageAction | RedirectAction | EmailAction | WebhookAction | TablesAction | FilesAction | DeckAction

/** The owner's editable definition (docs/SCHEMA.md section 3), including `actions`. */
export interface DraftDefinition {
	schemaVersion: number
	title: string
	description?: string | null
	settings: FormSettings
	fields: Record<string, FormField>
	pages: LayoutPage[]
	rules: Rule[]
	actions: FormAction[]
}

export const FORM_STATUS_UNPUBLISHED = 0
export const FORM_STATUS_PUBLISHED = 1
export const FORM_STATUS_CLOSED = 2

/** Whether a published form takes responses, by its limit and dates (docs/SCHEMA.md section 3.1). */
export interface FormAvailability {
	state: 'open' | 'scheduled' | 'ended' | 'full'
	/** Unix seconds, null when not set. */
	opensAt: number | null
	closesAt: number | null
	/** The lower of the form's and the server's limit, 0 for none. */
	cap: number
	/** Responses that count against the limit: those not on the waiting list. */
	responses: number
	/** Responses on the waiting list. */
	waitlisted?: number
	/** The form keeps a waiting list once it is full. */
	waitsWhenFull?: boolean
}

/** What a person may do with a form (docs/SCHEMA.md section 22.1). */
export type FormRole = 'owner' | 'editor' | 'reviewer'

/** One of the person's own folders in the list of forms (docs/SCHEMA.md section 24). */
export interface Folder {
	id: number
	name: string
	/** Its forms show in the Dashboard's Recent responses. On unless the person switched it off (section 26.3). */
	dashboard?: boolean
}

/** What a click on a pinned form does on the Dashboard (docs/SCHEMA.md section 26.2). */
export type PinTarget = 'responses' | 'form'

/** The person's own pin of a form on their Dashboard. */
export interface Pin {
	target: PinTarget
	position: number
}

/** A form as the owner API returns it. `draft` is only present on single-form calls. */
export interface OwnerForm {
	id: number
	/** The person's own folder it is in, null for none. Only the list of forms says. */
	folderId?: number | null
	/** The person's own pin of it on the Dashboard, null for none. Only the list of forms says. */
	pin?: Pin | null
	/** The person's role on it. Missing means they own it, as in answers from before sharing existed. */
	role?: FormRole
	/** Who owns it, for a form that was shared with the person. */
	ownerId?: string
	ownerName?: string
	/** The person may give up their access: it was shared with their own account, not through a group. */
	canLeave?: boolean
	title: string
	description: string | null
	status: number
	publicToken: string | null
	/** A custom address that leads to the form beside its token. */
	slug?: string | null
	/** Whether the public link asks for a password. The password itself never leaves the server. */
	hasPassword?: boolean
	/** Whether other websites may show the form in a frame, and which (empty means any). */
	embed?: boolean
	embedOrigins?: string[]
	latestVersionId: number | null
	/** When the form was archived (unix time), null if it is not. */
	archivedAt?: number | null
	/** Null until the form has been published. A closed or archived form takes no responses whatever this says. */
	availability?: FormAvailability | null
	/** Responses that arrived since the owner last opened the list of responses. */
	newCount?: number
	createdAt: number
	updatedAt: number
	/** Raised by every draft save; a save names the one it started from (docs/SCHEMA.md section 22.6). */
	revision?: number
	/** The form passed to an owner whose Files and Tables it cannot use yet, so it is closed until published again (docs/SCHEMA.md section 22.7). */
	destinationsPending?: boolean
	draft?: DraftDefinition
	hasUnpublishedChanges?: boolean
	/** Field ids that can no longer be used because a published field had them. */
	retiredIds?: string[]
}

/** A structural problem the server found in a draft (`path` like `fields.f_abc.label`). */
export interface DefinitionError {
	code: string
	path: string
}

/** The part of a stored version an entry is read through. */
export interface VersionDefinition {
	fields: Record<string, FormField>
	pages: LayoutPage[]
}

export interface EntryRecord {
	id: number
	versionId: number
	userId: string | null
	/** Unix seconds. */
	submittedAt: number
	/** The id of one of the administrator's statuses, or null for none (docs/SCHEMA.md section 20.2). */
	status?: string | null
	/** On the waiting list: it does not count against the limit until it is promoted (docs/SCHEMA.md section 3.2). */
	waitlisted?: boolean
	/** The owner's private note, or null. */
	note?: string | null
	data: Record<string, unknown>
}

/** A status a response can be given. The administrator keeps one list for the server. */
export interface ResponseStatus {
	id: string
	label: string
	color: string
}

/** One response with what its own page needs (docs/SCHEMA.md section 20.4). */
export interface EntryDetail {
	entry: EntryRecord
	version: VersionDefinition
	/** The response submitted just before this one, and the one just after, or null at either end. */
	previousId: number | null
	nextId: number | null
}

export interface EntriesPage {
	/** How many responses match the filter. Every response when there is none. */
	total: number
	/** How many the form has in all. */
	grandTotal: number
	/** True when a text or answer search stopped early, so `total` is a lower bound. */
	truncated: boolean
	entries: EntryRecord[]
	/** Definitions keyed by version id, for the versions the listed entries belong to. */
	versions: Record<string, VersionDefinition>
}

export type DeliveryStatus = 'queued' | 'success' | 'failed' | 'skipped'

/** One email or webhook delivery for one response. */
export interface Delivery {
	id: number
	entryId: number
	actionId: string
	type: string
	/** An address, a field label, or a webhook host. Never a full URL. */
	target: string | null
	status: DeliveryStatus
	attempt: number
	error: string | null
	createdAt: number
	updatedAt: number | null
	nextAttemptAt: number | null
}

export interface DeliveriesPage {
	total: number
	rows: Delivery[]
}
