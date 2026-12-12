/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import moment from '@nextcloud/moment'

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
 * The date format chosen by the user in the settings.
 * Falls back to the Nextcloud locale when unset (public pages, fresh state).
 *
 * @return {string} 'locale' or one of DATE_FORMATS
 */
export function getDateFormat() {
	return OCA.Cospend?.state?.dateFormat || DATE_FORMAT_LOCALE
}

/**
 * Format a date for display, following the user's date format setting.
 * Always compact/numeric: the verbose localized date format (with the month
 * name) is never used, to keep the output narrow.
 *
 * @param {string|number|Date|moment.Moment} value anything moment() accepts
 * @param {boolean} withTime include the time of day
 * @param {boolean} withSeconds include seconds (implies withTime)
 * @return {string} the formatted date
 */
export function formatDate(value, withTime = false, withSeconds = false) {
	const format = getDateFormat()
	if (format === DATE_FORMAT_LOCALE) {
		return moment(value).format(withSeconds ? 'L LTS' : (withTime ? 'L LT' : 'L'))
	}
	return moment(value).format(withSeconds ? format + ' HH:mm:ss' : (withTime ? format + ' HH:mm' : format))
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
	return formatDate(moment.unix(timestamp), withTime, withSeconds)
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
