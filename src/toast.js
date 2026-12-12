/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Lazy wrapper around the toast helpers of @nextcloud/dialogs.
 * The dialogs bundle carries the toast translations of every language inline,
 * so it must not be loaded with the app's initial bundle: the first call
 * triggers the dynamic import, subsequent calls reuse it.
 */
let dialogsPromise

function loadDialogs() {
	dialogsPromise ??= import('@nextcloud/dialogs')
	return dialogsPromise
}

/** @type {typeof import('@nextcloud/dialogs').showSuccess} */
export const showSuccess = (...args) => loadDialogs().then((dialogs) => dialogs.showSuccess(...args))

/** @type {typeof import('@nextcloud/dialogs').showError} */
export const showError = (...args) => loadDialogs().then((dialogs) => dialogs.showError(...args))

/** @type {typeof import('@nextcloud/dialogs').showWarning} */
export const showWarning = (...args) => loadDialogs().then((dialogs) => dialogs.showWarning(...args))

/** @type {typeof import('@nextcloud/dialogs').showInfo} */
export const showInfo = (...args) => loadDialogs().then((dialogs) => dialogs.showInfo(...args))
