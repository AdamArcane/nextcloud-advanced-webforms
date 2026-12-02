/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import DashboardWidget from './components/dashboard/DashboardWidget.vue'
import './dashboard.css'

// The two Forms widgets on the Dashboard (docs/SCHEMA.md section 26). They are registered by id, and the Dashboard
// hands each one an element to draw into.

interface DashboardApi {
	register: (id: string, render: (element: HTMLElement) => void) => void
}

const WIDGETS: Record<string, 'recent' | 'pinned'> = {
	webforms_recent_responses: 'recent',
	webforms_pinned_forms: 'pinned',
}

window.addEventListener('DOMContentLoaded', () => {
	const dashboard = (window as unknown as { OCA?: { Dashboard?: DashboardApi } }).OCA?.Dashboard
	if (!dashboard) {
		return
	}
	for (const [id, kind] of Object.entries(WIDGETS)) {
		dashboard.register(id, (element) => {
			createApp(DashboardWidget, { kind }).mount(element)
		})
	}
})
