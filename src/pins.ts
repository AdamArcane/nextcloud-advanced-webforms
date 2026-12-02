/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { OwnerForm } from './types.ts'

/** The most pins a person has (docs/SCHEMA.md section 26.2), the same as the server. */
export const MAX_PINS = 20

function byPosition(a: OwnerForm, b: OwnerForm): number {
	return (a.pin?.position ?? 0) - (b.pin?.position ?? 0) || a.id - b.id
}

/** Every form the person pinned, in the order they chose. Archived ones are included: the server counts them. */
function allPinned(forms: readonly OwnerForm[]): OwnerForm[] {
	return forms.filter((form) => form.pin != null).sort(byPosition)
}

/** The forms the person pinned, in the order they chose, without archived forms: the Dashboard skips those. */
export function pinnedForms(forms: readonly OwnerForm[]): OwnerForm[] {
	return allPinned(forms).filter((form) => form.archivedAt == null)
}

/**
 * Every pinned form's id after moving one a place up (-1) or down (1) among the pins that show, or null when it
 * cannot move that way. The server wants all of the pins, archived ones too, so those keep their places.
 */
export function movedOrder(forms: readonly OwnerForm[], formId: number, delta: -1 | 1): number[] | null {
	const all = allPinned(forms)
	const index = all.findIndex((form) => form.id === formId)
	if (index < 0) {
		return null
	}
	let target = index + delta
	while (target >= 0 && target < all.length && all[target]!.archivedAt != null) {
		target += delta
	}
	if (target < 0 || target >= all.length) {
		return null
	}
	const ids = all.map((form) => form.id)
	;[ids[index], ids[target]] = [ids[target]!, ids[index]!]
	return ids
}
