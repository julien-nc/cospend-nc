/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createAppConfig } from '@nextcloud/vite-config'

const isProduction = process.env.NODE_ENV === 'production'

export default createAppConfig({
	main: 'src/main.js',
	sharePassword: 'src/sharePassword.js',
	adminSettings: 'src/adminSettings.js',
	dashboard: 'src/dashboard.js',
	demoPlugin: 'src/demoPlugin/index.js',
}, {
	config: {
		css: {
			modules: {
				localsConvention: 'camelCase',
			},
			/*
			preprocessorOptions: {
				scss: {
					api: 'modern-compiler',
				},
			},
			*/
		},
		build: {
			cssCodeSplit: true,
			rolldownOptions: {
				output: {
					codeSplitting: {
						groups: [
							// keep the demo plugin's late-defined view in its own lazy chunk:
							// without this, the default "common" group merges it into an eagerly
							// loaded chunk, turning the dynamic import() showcase into a no-op
							{
								name: 'demoLateView',
								test: /DemoLate/,
								priority: 1,
								minSize: 0,
								// only capture the late view modules themselves: their
								// dependencies are shared with all entries and must stay
								// in eager chunks
								includeDependenciesRecursively: false,
							},
							// Heavy libraries that are only used inside lazily loaded views
							// must be kept out of the default "shared" chunk: that chunk is
							// statically loaded by every entry (even the share password
							// page), and the default "shared" group hoists any module used
							// by at least two chunks into it, even when all importers are
							// lazy. Matched dependencies stay in lazily loaded chunks
							// thanks to automatic chunking, so shared modules like the vue
							// runtime are not duplicated.
							{
								// emoji database and picker, only used by the category /
								// payment mode emoji pickers and the emoji autocompletion
								// of NcRichContenteditable in the (lazy) bill form. The
								// emoji.mjs helper must be captured too, otherwise it is
								// hoisted into the statically loaded shared chunk and
								// drags this chunk with it.
								name: 'emoji-mart',
								test: /[\\/]emoji-mart-vue-fast[\\/]|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]chunks[\\/](emoji|NcEmojiPicker)\.mjs|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]components[\\/]NcEmojiPicker[\\/]index\.mjs/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
							{
								// date picker, only used by the bill form, the settlement
								// view and the statistics view (its date-fns locale imports
								// stay dynamic so only the needed locale is fetched). The
								// component's public index module must be captured too,
								// otherwise it is hoisted into the shared chunk and
								// statically imports this chunk.
								name: 'date-picker',
								test: /[\\/]@vuepic[\\/]vue-datepicker[\\/]|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]chunks[\\/]NcDateTimePicker\.mjs|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]components[\\/]NcDateTimePicker[\\/]index\.mjs/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
							{
								// markdown rendering pipeline of NcRichText, only used by
								// the bill form (NcRichContenteditable) and the activity
								// entries. unist-* helpers are intentionally not captured:
								// they are statically imported through NcAvatar's autolink
								// helper and would make this chunk eager again. rehype
								// highlight is dynamically imported by NcRichText and
								// stays in its own lazy chunk along with highlight.js.
								name: 'rich-text',
								test: /[\\/]node_modules[\\/](micromark[^\\/]*|mdast[^\\/]*|remark[^\\/]*|rehype-external-links|rehype-react|unified|vfile[^\\/]*|property-information|hast[^\\/]*|decode-named-character-reference|character-[^\\/]*|trim-lines|trough|bail|devlop|zwitch|comma-separated-tokens|space-separated-tokens|is-plain-obj|extend|estree-util-is-identifier-name|is-absolute-url|html-url-attributes)[\\/]|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/](chunks[\\/]NcRichText\.mjs|components[\\/]NcRichText[\\/]index\.mjs)/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
							{
								// color picker (emoji-mart-like weight), only used by the
								// category / payment mode pickers
								name: 'color-picker',
								test: /[\\/]@ckpack[\\/]vue-color[\\/]|[\\/]@ctrl[\\/]tinycolor[\\/]|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]chunks[\\/]NcColorPicker\.mjs|[\\/]@nextcloud[\\/]vue[\\/]dist[\\/]components[\\/]NcColorPicker[\\/]index\.mjs/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
							{
								// the app sidebar and its tabs are only reachable through
								// the lazily loaded CospendAppSidebar, but the default
								// "common" group merges them into an eager entry chunk,
								// which then statically drags the emoji, rich-text and
								// highlight.js chunks along
								name: 'app-sidebar',
								test: /[\\/]src[\\/](CategoryOrPmManagement|CurrencyManagement)\.vue|[\\/]src[\\/]components[\\/](CospendAppSidebar|ActivityTabSidebar|ActivityEntry|ActivityHighlight|SharingTabSidebar|SettingsTabSidebar|CategoryOrPm|ProjectCurrency|QRCode)\.vue/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
							{
								// dialogs bundle, carries the toast translations of every
								// language inline and is only loaded on first toast /
								// file picker use
								name: 'dialogs',
								test: /[\\/]@nextcloud[\\/]dialogs[\\/]dist[\\/]/,
								priority: 1,
								includeDependenciesRecursively: false,
							},
						],
					},
				},
			},
			// caused issues with NcAvatar (TypeError: can't access property "needReadable", this._readableState is undefined)
			rollupOptions: {
				treeshake: {
					// Remove unused module exports
					moduleSideEffects: false,
					// Optimize property access
					propertyReadSideEffects: false,
				},
			},
		},
	},
	inlineCSS: { relativeCSSInjection: true },
	minify: isProduction,
	// target: 'esnext',
})
