// Teamseiten: Standortfilter der Teamübersicht und Standortauswahl für die Terminbuchung.
// Klicks werden am document abgefangen, weil die Vue-Instanz auf #app das DOM beim Mounten neu aufbaut
// und direkt gebundene Listener dabei verloren gingen.

const STORAGE_KEY = 'team-filter:' + window.location.pathname

function applyFilter(button, remember = true) {
	const overview = button.closest('[data-team-overview]')
	if (!overview) {
		return
	}
	const value = button.dataset.teamFilter
	if (remember) {
		try {
			window.sessionStorage.setItem(STORAGE_KEY, value)
		} catch (error) {
			// Speicher nicht verfügbar (z. B. privater Modus): Filter gilt dann nur für diesen Seitenaufruf
		}
	}

	if (value === 'all') {
		delete overview.dataset.teamActiveFilter
	} else {
		overview.dataset.teamActiveFilter = value
	}

	overview.querySelectorAll('[data-team-filter]').forEach((filterButton) => {
		filterButton.setAttribute('aria-pressed', String(filterButton === button))
	})

	let visible = 0
	overview.querySelectorAll('[data-team-member]').forEach((card) => {
		const locations = (card.dataset.teamLocations || '').split(' ')
		const match = value === 'all' || locations.includes(value)
		card.hidden = !match
		if (match) {
			visible++
		}
		// Persönliche Behandlungszeiten: bei aktivem Filter nur die des gewählten Standorts
		card.querySelectorAll('[data-team-hours-location]').forEach((row) => {
			row.hidden = value !== 'all' && row.dataset.teamHoursLocation !== value
		})
	})

	// Öffnungszeiten: nur den gewählten Standort zeigen
	overview.querySelectorAll('[data-team-location]').forEach((location) => {
		location.hidden = value !== 'all' && location.dataset.teamLocation !== value
	})

	const status = overview.querySelector('[data-team-status]')
	if (status) {
		const people = visible === 1 ? 'Teammitglied' : 'Teammitglieder'
		status.textContent = value === 'all'
			? `Alle Standorte: ${visible} ${people}.`
			: `${button.textContent.trim()}: ${visible} ${people}.`
	}
}

// Zurück aus einem Profil (Brotkrumen-Link oder Zurück-Taste): zuletzt gewählten Standort wieder aktivieren
function restoreFilter() {
	const overview = document.querySelector('[data-team-overview]')
	if (!overview) {
		return
	}
	let value = null
	try {
		value = window.sessionStorage.getItem(STORAGE_KEY)
	} catch (error) {
		return
	}
	if (!value || value === 'all') {
		return
	}
	const navigation = window.performance?.getEntriesByType?.('navigation')[0]
	const teamPath = window.location.origin + window.location.pathname.replace(/\/$/, '') + '/'
	const fromProfile = document.referrer.startsWith(teamPath)
	if (!fromProfile && navigation?.type !== 'back_forward') {
		return
	}
	const button = [...overview.querySelectorAll('[data-team-filter]')].find((candidate) => candidate.dataset.teamFilter === value)
	if (button) {
		applyFilter(button, false)
	}
}

export function initTeam() {
	// Erst nach dem Mounten der Vue-Instanz (ebenfalls bei DOMContentLoaded) wiederherstellen
	document.addEventListener('DOMContentLoaded', () => window.setTimeout(restoreFilter, 0))

	document.addEventListener('click', (event) => {
		const target = event.target
		if (!(target instanceof Element)) {
			return
		}

		const filterButton = target.closest('[data-team-filter]')
		if (filterButton) {
			applyFilter(filterButton)
			return
		}

		const opener = target.closest('[data-team-dialog-open]')
		if (opener) {
			const dialog = document.getElementById(opener.dataset.teamDialogOpen)
			if (dialog && typeof dialog.showModal === 'function') {
				event.preventDefault()
				dialog.showModal()
			}
			return
		}

		// Klick auf den abgedunkelten Hintergrund schließt den Dialog
		if (target instanceof HTMLDialogElement && target.classList.contains('team-dialog')) {
			target.close()
		}
	})
}
