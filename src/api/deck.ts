/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { toApiError, url } from './http.ts'

export interface DeckBoard {
	id: number
	title: string
	color: string
}

export interface DeckBoardList {
	/** False when Deck is not installed. */
	available: boolean
	boards: DeckBoard[]
}

export interface DeckBoardDetails {
	stacks: { id: number, title: string }[]
	labels: { id: number, title: string, color: string }[]
}

/** The Deck boards the user may add cards to. `available` is false when Deck is off. */
export async function fetchDeckBoards(): Promise<DeckBoardList> {
	try {
		return (await axios.get<DeckBoardList>(url('/deck/boards'))).data
	} catch (error) {
		throw toApiError(error)
	}
}

/** One board's lists and labels. */
export async function fetchDeckBoard(boardId: number): Promise<DeckBoardDetails> {
	try {
		return (await axios.get<DeckBoardDetails>(url('/deck/boards/' + boardId))).data
	} catch (error) {
		throw toApiError(error)
	}
}
