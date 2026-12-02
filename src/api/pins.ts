/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Pin, PinTarget } from '../types.ts'

import axios from '@nextcloud/axios'
import { toApiError, url } from './http.ts'

// The caller's own pins on the Dashboard (docs/SCHEMA.md section 26.4). A pin the server refuses rejects with an
// ApiError of status 422 whose error is `pin_target_invalid`, `pin_limit` or `pin_order_invalid`.

async function call<T>(request: Promise<{ data: T }>): Promise<T> {
	try {
		return (await request).data
	} catch (error) {
		throw toApiError(error)
	}
}

/** Pin a form, or change what an existing pin does. */
export function pinForm(formId: number, target: PinTarget): Promise<Pin> {
	return call(axios.put<Pin>(url('/forms/' + formId + '/pin'), { target }))
}

export async function unpinForm(formId: number): Promise<void> {
	await call(axios.delete(url('/forms/' + formId + '/pin')))
}

/** Set the order of the person's pins: every one of them, in the order they should appear. */
export async function orderPins(formIds: number[]): Promise<void> {
	await call(axios.put(url('/pins/order'), { formIds }))
}
