/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale } from '@nextcloud/l10n'

/**
 * Value of the `dateFormat` user option meaning "follow the Nextcloud locale"
 */
export const DATE_FORMAT_LOCALE = 'locale'

/**
 * Date format choices for the settings, as moment tokens.
 * These values are stored as-is in the user options.
 */
export const DATE_FORMATS = [
	'DD/MM/YYYY',
	'DD.MM.YYYY',
	'MM/DD/YYYY',
	'YYYY-MM-DD',
]

/**
 * Current time as a unix timestamp in seconds.
 *
 * @return {number} unix timestamp in seconds
 */
export function nowUnix() {
	return Math.floor(Date.now() / 1000)
}

/**
 * The date format chosen by the user in the settings.
 * Falls back to the Nextcloud locale when unset (public pages, fresh state).
 *
 * @return {string} 'locale' or one of DATE_FORMATS
 */
export function getDateFormat() {
	return OCA.Cospend?.state?.dateFormat || DATE_FORMAT_LOCALE
}

/**
 * Convert a date-ish value to a Date object.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {Date} the corresponding date
 */
export function parseDate(value) {
	if (value instanceof Date) {
		return value
	}
	return new Date(typeof value === 'number' ? value * 1000 : value)
}

/**
 * Parse a date-only 'YYYY-MM-DD' string as a local date (midnight local time).
 * `new Date(value)` alone would parse it as UTC midnight and shift the day in
 * some timezones.
 *
 * @param {string} value the 'YYYY-MM-DD' string to parse
 * @return {Date} the corresponding local date
 */
export function parseDateOnly(value) {
	const [year, month, day] = value.split('-').map((part) => parseInt(part, 10))
	return new Date(year, month - 1, day)
}

/**
 * Format a date as a local 'YYYY-MM-DD' string.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the 'YYYY-MM-DD' string
 */
export function formatDateIso(value) {
	const date = parseDate(value)
	const pad = (n) => String(n).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/**
 * Format a date for display, following the user's date format setting.
 * Always compact/numeric: the verbose localized date format (with the month
 * name) is never used, to keep the output narrow.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @param {boolean} withTime include the time of day
 * @param {boolean} withSeconds include seconds (implies withTime)
 * @return {string} the formatted date
 */
export function formatDate(value, withTime = false, withSeconds = false) {
	const date = parseDate(value)
	const format = getDateFormat()
	if (format === DATE_FORMAT_LOCALE) {
		return new Intl.DateTimeFormat(getCanonicalLocale() || undefined, {
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			...((withTime || withSeconds) ? { hour: 'numeric', minute: '2-digit' } : {}),
			...(withSeconds ? { second: '2-digit' } : {}),
		}).format(date)
	}
	const pad = (n) => String(n).padStart(2, '0')
	const day = pad(date.getDate())
	const month = pad(date.getMonth() + 1)
	const year = String(date.getFullYear())
	// moment tokens 'DD/MM/YYYY' and friends, ordered like the stored setting
	const dateParts = {
		'DD/MM/YYYY': [day, month, year],
		'DD.MM.YYYY': [day, month, year],
		'MM/DD/YYYY': [month, day, year],
		'YYYY-MM-DD': [year, month, day],
	}[format].join(format === 'DD.MM.YYYY' ? '.' : (format === 'YYYY-MM-DD' ? '-' : '/'))
	let formatted = dateParts
	if (withTime || withSeconds) {
		formatted += ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes())
	}
	if (withSeconds) {
		formatted += ':' + pad(date.getSeconds())
	}
	return formatted
}

/**
 * Same as formatDate() for unix timestamps (in seconds)
 *
 * @param {number} timestamp unix timestamp in seconds
 * @param {boolean} withTime include the time of day
 * @param {boolean} withSeconds include seconds (implies withTime)
 * @return {string} the formatted date
 */
export function formatUnixDate(timestamp, withTime = false, withSeconds = false) {
	return formatDate(timestamp, withTime, withSeconds)
}

/**
 * Human readable relative time ("5 minutes ago"), following the user's
 * locale, similar to moment's fromNow().
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the formatted relative time
 */
export function formatRelativeTime(value) {
	const date = parseDate(value)
	const formatter = new Intl.RelativeTimeFormat(getCanonicalLocale() || undefined, { numeric: 'auto' })
	const diffSeconds = Math.round((date.getTime() - Date.now()) / 1000)
	const absSeconds = Math.abs(diffSeconds)
	const thresholds = [
		[45, 'second', 1],
		[3600, 'minute', 60],
		[86400, 'hour', 3600],
		[2592000, 'day', 86400],
		[31536000, 'month', 2592000],
		[Infinity, 'year', 31536000],
	]
	for (const [limit, unit, unitSeconds] of thresholds) {
		if (absSeconds < limit) {
			return formatter.format(Math.round(diffSeconds / unitSeconds), unit)
		}
	}
	// unreachable, Infinity is the last threshold
	return formatter.format(Math.round(diffSeconds / 31536000), 'year')
}

/**
 * Unicode tokens of the chosen format, for NcDateTimePicker's `format` prop.
 * Returns undefined for the locale setting so the picker keeps using its
 * localized default format.
 *
 * @param {boolean} withTime include the time of day
 * @return {string|undefined} Unicode date format tokens
 */
export function getPickerDateFormat(withTime = false) {
	const format = getDateFormat()
	if (format === DATE_FORMAT_LOCALE) {
		return undefined
	}
	const unicodeTokens = {
		'DD/MM/YYYY': 'dd/MM/yyyy',
		'DD.MM.YYYY': 'dd.MM.yyyy',
		'MM/DD/YYYY': 'MM/dd/yyyy',
		'YYYY-MM-DD': 'yyyy-MM-dd',
	}[format]
	return withTime ? unicodeTokens + ' HH:mm' : unicodeTokens
}
