/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'
import type { OwnerForm, PinTarget } from './types.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { orderPins, pinForm, unpinForm } from './api/pins.ts'
import { ApiError } from './api/http.ts'
import { MAX_PINS, movedOrder, pinnedForms } from './pins.ts'

/**
 * The person's pins on the Dashboard and what the list of forms does with them (docs/SCHEMA.md section 26).
 *
 * @param forms the list of forms, whose `pin` this keeps in step
 */
export function usePins(forms: Ref<OwnerForm[]>) {
	function setPin(formId: number, pin: OwnerForm['pin']): void {
		forms.value = forms.value.map((form) => (form.id === formId ? { ...form, pin } : form))
	}

	/** Pin a form, or change what its pin does. Shown at once, and put back if the server says no. */
	async function pin(form: OwnerForm, target: PinTarget): Promise<void> {
		const previous = form.pin ?? null
		if (previous === null && forms.value.filter((one) => one.pin != null).length >= MAX_PINS) {
			showError(t('webforms', 'You can pin up to {max} forms.', { max: MAX_PINS }))
			return
		}
		const last = Math.max(0, ...forms.value.map((one) => one.pin?.position ?? 0))
		setPin(form.id, { target, position: previous?.position ?? last + 1 })
		try {
			setPin(form.id, await pinForm(form.id, target))
		} catch (error) {
			setPin(form.id, previous)
			showError(error instanceof ApiError && error.errors.some((one) => one.code === 'pin_limit')
				? t('webforms', 'You can pin up to {max} forms.', { max: MAX_PINS })
				: t('webforms', 'Could not pin the form.'))
		}
	}

	async function unpin(form: OwnerForm): Promise<void> {
		const previous = form.pin ?? null
		setPin(form.id, null)
		try {
			await unpinForm(form.id)
		} catch {
			setPin(form.id, previous)
			showError(t('webforms', 'Could not unpin the form.'))
		}
	}

	/** Move a pin one place up (-1) or down (1) among the pins that show. */
	async function move(form: OwnerForm, delta: -1 | 1): Promise<void> {
		const order = movedOrder(forms.value, form.id, delta)
		if (order === null) {
			return
		}
		const before = forms.value
		forms.value = forms.value.map((one) => {
			const place = order.indexOf(one.id)
			return place < 0 || one.pin == null ? one : { ...one, pin: { ...one.pin, position: place + 1 } }
		})
		try {
			await orderPins(order)
		} catch {
			forms.value = before
			showError(t('webforms', 'Could not move the pin.'))
		}
	}

	/** Whether a pin can move that way, to show only the buttons that do something. */
	function canMove(form: OwnerForm, delta: -1 | 1): boolean {
		return form.pin != null && movedOrder(forms.value, form.id, delta) !== null
	}

	return { pin, unpin, move, canMove, pinned: () => pinnedForms(forms.value) }
}
