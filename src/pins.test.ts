/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { OwnerForm, PinTarget } from './types.ts'

import { describe, expect, it } from 'vitest'
import { movedOrder, pinnedForms } from './pins.ts'

function pinned(id: number, position: number | null, archivedAt: number | null = null, target: PinTarget = 'responses'): OwnerForm {
	return { id, title: 'Form ' + id, archivedAt, pin: position === null ? null : { target, position } } as OwnerForm
}

describe('pinned forms', () => {
	it('lists the pinned forms in the order chosen, without archived ones', () => {
		const forms = [pinned(1, 3), pinned(2, null), pinned(3, 1), pinned(4, 2, 100)]
		expect(pinnedForms(forms).map((form) => form.id)).toEqual([3, 1])
	})

	it('breaks a tie by id', () => {
		expect(pinnedForms([pinned(5, 1), pinned(2, 1)]).map((form) => form.id)).toEqual([2, 5])
	})
})

describe('moving a pin', () => {
	it('swaps it with its neighbour', () => {
		const forms = [pinned(1, 1), pinned(2, 2), pinned(3, 3)]
		expect(movedOrder(forms, 2, -1)).toEqual([2, 1, 3])
		expect(movedOrder(forms, 2, 1)).toEqual([1, 3, 2])
	})

	it('cannot move past either end', () => {
		const forms = [pinned(1, 1), pinned(2, 2)]
		expect(movedOrder(forms, 1, -1)).toBeNull()
		expect(movedOrder(forms, 2, 1)).toBeNull()
	})

	it('knows nothing of a form that is not pinned', () => {
		expect(movedOrder([pinned(1, 1), pinned(2, null)], 2, -1)).toBeNull()
	})

	it('steps over an archived pin but still sends it, because the server wants every pin', () => {
		const forms = [pinned(1, 1), pinned(2, 2, 100), pinned(3, 3)]
		expect(movedOrder(forms, 3, -1)).toEqual([3, 2, 1])
		expect(movedOrder(forms, 1, 1)).toEqual([3, 2, 1])
	})

	it('cannot move when only archived pins lie that way', () => {
		expect(movedOrder([pinned(1, 1), pinned(2, 2, 100)], 1, 1)).toBeNull()
	})
})
