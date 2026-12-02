/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Delivery, DeliveryStatus } from '../types.ts'

import { t } from '@nextcloud/l10n'

export function statusLabel(status: DeliveryStatus): string {
	switch (status) {
		case 'success': return t('webforms', 'Sent')
		case 'failed': return t('webforms', 'Failed')
		case 'skipped': return t('webforms', 'Skipped')
		default: return t('webforms', 'Waiting')
	}
}

export function typeLabel(type: string): string {
	switch (type) {
		case 'email': return t('webforms', 'Email')
		case 'webhook': return t('webforms', 'Webhook')
		case 'tables': return t('webforms', 'Tables')
		case 'files': return t('webforms', 'CSV file')
		case 'deck': return t('webforms', 'Deck')
		default: return type || t('webforms', 'Action')
	}
}

/**
 * Why a delivery did not go through, in words the owner can act on. The server
 * records short codes (lib/Actions/ActionRunner.php); anything unrecognised is
 * shown as it came.
 */
export function describeDeliveryError(error: string | null): string {
	if (error === null || error === '') {
		return ''
	}
	switch (error) {
		case 'no_recipient': return t('webforms', 'The respondent did not give a usable email address.')
		case 'no_account_email': return t('webforms', 'That Nextcloud account has no email address set.')
		case 'not_signed_in': return t('webforms', 'The respondent was not signed in, so there is no account to email.')
		case 'rate_limited': return t('webforms', 'Too many emails to respondents were sent for this form in the last hour.')
		case 'secret_missing': return t('webforms', 'The webhook has no signing secret. Generate a new one in the Actions tab.')
		case 'bad_url': return t('webforms', 'The webhook address is not valid.')
		case 'files_not_writable': return t('webforms', 'You can no longer change the CSV file or create it in that folder.')
		case 'files_not_a_file': return t('webforms', 'Something other than a file is in the way of the CSV file path.')
		case 'files_too_large': return t('webforms', 'The CSV file is larger than 20 MB. Choose a new file in the action.')
		case 'files_busy': return t('webforms', 'The CSV file was in use. It will be tried again.')
		case 'files_storage_full': return t('webforms', 'Your Files storage is full.')
		case 'files_bad_action': return t('webforms', 'The CSV file path is not valid.')
		case 'deck_unavailable': return t('webforms', 'The Deck app is not available on this server. It will be tried again.')
		case 'deck_not_found': return t('webforms', 'The Deck board or list no longer exists. Choose another in the action.')
		case 'deck_forbidden': return t('webforms', 'You can no longer add cards to that Deck board.')
		case 'deck_archived': return t('webforms', 'The Deck board is archived. Restore it or choose another board.')
		case 'deck_rejected': return t('webforms', 'Deck did not accept the card.')
		case 'deck_error': return t('webforms', 'Deck could not add the card. It will be tried again.')
		case 'deck_bad_action': return t('webforms', 'The Deck action is not set up correctly.')
		case 'bad_recipient': return t('webforms', 'The email has no valid recipient set.')
		case 'action_missing': return t('webforms', 'This action was removed from the form.')
		case 'entry_deleted': return t('webforms', 'The response was deleted before this could be sent.')
		case 'unexpected_error': return t('webforms', 'Something unexpected went wrong. Check the Nextcloud log.')
		case 'unsupported_action': return t('webforms', 'This kind of action is not supported.')
	}
	const status = /^http_(\d{3})$/.exec(error)
	if (status) {
		return t('webforms', 'The receiver answered with HTTP {status}.', { status: status[1] })
	}
	if (error.startsWith('request_failed:')) {
		return t('webforms', 'The request could not be made:{detail}', { detail: error.slice('request_failed:'.length) })
	}
	if (error.startsWith('mail_failed:')) {
		return t('webforms', 'The mail server refused it:{detail}', { detail: error.slice('mail_failed:'.length) })
	}
	return error
}

/** Failed deliveries are the only ones that can be retried by hand. */
export function canRetry(delivery: Delivery): boolean {
	return delivery.status === 'failed'
}
