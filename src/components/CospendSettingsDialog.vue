<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<!--
  - @copyright Copyright (c) 2021 Julien Veyssier <julien-nc@posteo.net>
  -
  - @author Julien Veyssier <julien-nc@posteo.net>
  -
  - @license GNU AGPL version 3 or any later version
  -
  - This program is free software: you can redistribute it and/or modify
  - it under the terms of the GNU Affero General Public License as
  - published by the Free Software Foundation, either version 3 of the
  - License, or (at your option) any later version.
  -
  - This program is distributed in the hope that it will be useful,
  - but WITHOUT ANY WARRANTY; without even the implied warranty of
  - MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
  - GNU Affero General Public License for more details.
  -
  - You should have received a copy of the GNU Affero General Public License
  - along with this program. If not, see <http://www.gnu.org/licenses/>.
-->

<template>
	<div id="settings-container">
		<NcAppSettingsDialog
			v-model:open="showSettings"
			class="cospend-settings-dialog"
			:name="t('cospend', 'Cospend settings')"
			:show-navigation="true"
			:no-version="true"
			container="#settings-container">
			<NcAppSettingsSection v-if="!pageIsPublic"
				id="import"
				:name="t('cospend', 'Import projects')">
				<template #icon>
					<FileImportIcon :size="20" />
				</template>
				<NcButton @click="onImportClick">
					<template #icon>
						<NcLoadingIcon v-if="importingProject" />
						<FileImportIcon v-else :size="20" />
					</template>
					{{ t('cospend', 'Import csv project') }}
				</NcButton>
				<NcButton @click="onImportSWClick">
					<template #icon>
						<NcLoadingIcon v-if="importingSWProject" />
						<FileImportIcon v-else :size="20" />
					</template>
					{{ t('cospend', 'Import SplitWise project') }}
				</NcButton>
			</NcAppSettingsSection>
			<NcAppSettingsSection v-if="!pageIsPublic"
				id="export"
				:name="t('cospend', 'Export location')">
				<template #icon>
					<FolderOutlineIcon :size="20" />
				</template>
				<NcTextField
					:model-value="outputDir"
					:label="t('cospend', 'Export directory')"
					:show-trailing-button="!!outputDir"
					@trailing-button-click="resetOutputDir"
					@click="onOutputDirClick">
					<template #icon>
						<FolderOutlineIcon :size="20" />
					</template>
				</NcTextField>
				<NcButton @click="onOutputDirClick">
					<template #icon>
						<FileImportIcon :size="20" />
					</template>
					{{ t('cospend', 'Select export directory') }}
				</NcButton>
			</NcAppSettingsSection>
			<NcAppSettingsSection
				id="sort"
				:name="t('cospend', 'Sort criterias')">
				<template #icon>
					<SortIcon :size="20" />
				</template>
				<div v-if="!pageIsPublic">
					<NcSelect
						:model-value="selectedSortOrder"
						:input-label="t('cospend', 'Projects order')"
						:options="Object.values(sortOrderOptions)"
						:clearable="false"
						@update:model-value="sortOrder = $event.value ?? 'name'; onSortOrderChange()" />
				</div>
				<NcSelect
					:model-value="selectedMemberOrder"
					:input-label="t('cospend', 'Members order')"
					:options="Object.values(memberOrderOptions)"
					:clearable="false"
					@update:model-value="memberOrder = $event.value ?? 'name'; onMemberOrderChange()" />
			</NcAppSettingsSection>
			<NcAppSettingsSection
				id="misc"
				:name="t('cospend', 'Misc')">
				<template #icon>
					<CogIcon :size="20" />
				</template>
				<NcInputField
					v-model.number="maxPrecision"
					type="number"
					min="2"
					max="10"
					step="1"
					:label="t('cospend', 'Maximum decimal precision to show in balances')"
					@update:model-value="onMaxPrecisionChange" />
				<NcSelect
					:model-value="selectedDateFormat"
					:input-label="t('cospend', 'Date format')"
					:options="Object.values(dateFormatOptions)"
					:clearable="false"
					@update:model-value="dateFormat = $event.value ?? 'locale'; onDateFormatChange()" />
				<NcFormBox>
					<NcFormBoxSwitch
						v-model="hideOwnBalance"
						@update:model-value="onCheckboxChange($event, 'hideOwnBalance')">
						{{ t('cospend', 'Hide my balance') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch
						v-model="useTime"
						@update:model-value="onCheckboxChange($event, 'useTime')">
						{{ t('cospend', 'Use time in dates') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch
						v-model="showMyBalance"
						@update:model-value="onCheckboxChange($event, 'showMyBalance')">
						{{ t('cospend', 'Show my cumulated balance') }}
					</NcFormBoxSwitch>
				</NcFormBox>
			</NcAppSettingsSection>
			<NcAppSettingsSection
				id="about"
				:name="t('cospend', 'About Cospend')">
				<template #icon>
					<InformationOutlineIcon :size="20" />
				</template>
				<div class="about">
					<label>
						{{ '♥ ' + t('cospend', 'Thanks for using Cospend') + ' ♥ (v' + cospendVersion + ')' }}
					</label>
					<NcFormBox>
						<NcFormBoxButton
							:label="t('cospend', 'Bug/issue tracker')"
							description="https://github.com/julien-nc/cospend-nc/issues"
							href="https://github.com/julien-nc/cospend-nc/issues"
							target="_blank" />
						<NcFormBoxButton
							:label="t('cospend', 'Translation')"
							description="https://crowdin.com/project/moneybuster"
							href="https://crowdin.com/project/moneybuster"
							target="_blank" />
						<NcFormBoxButton
							:label="t('cospend', 'User documentation')"
							description="https://github.com/julien-nc/cospend-nc/blob/master/docs/user.md"
							href="https://github.com/julien-nc/cospend-nc/blob/master/docs/user.md"
							target="_blank" />
						<NcFormBoxButton
							:label="t('cospend', 'Admin documentation')"
							description="https://github.com/julien-nc/cospend-nc/blob/master/docs/admin.md"
							href="https://github.com/julien-nc/cospend-nc/blob/master/docs/admin.md"
							target="_blank" />
						<NcFormBoxButton
							:label="t('cospend', 'Developer documentation')"
							description="https://github.com/julien-nc/cospend-nc/blob/master/docs/dev.md"
							href="https://github.com/julien-nc/cospend-nc/blob/master/docs/dev.md"
							target="_blank" />
					</NcFormBox>
				</div>
			</NcAppSettingsSection>
			<NcAppSettingsSection v-for="section in pluginSettingsSections"
				:id="'plugin-' + section.plugin.id + '-' + section.ep.id"
				:key="section.plugin.id + ':' + section.ep.id"
				:name="section.ep.name">
				<template #icon>
					<PluginIcon :src="section.ep.icon" />
				</template>
				<PluginHost
					:tag="section.ep.view"
					:plugin-id="section.plugin.id"
					:plugin-context="pluginContext" />
			</NcAppSettingsSection>
		</NcAppSettingsDialog>
	</div>
</template>

<script lang="ts">
import FileImportIcon from 'vue-material-design-icons/FileImport.vue'
import FolderOutlineIcon from 'vue-material-design-icons/FolderOutline.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import SortIcon from 'vue-material-design-icons/Sort.vue'
import CogIcon from 'vue-material-design-icons/Cog.vue'

import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'

import { subscribe, unsubscribe, emit } from '@nextcloud/event-bus'
import { showSuccess } from '../toast.js'
import { importCospendProject, importSWProject } from '../utils.js'

import PluginHost from '../plugin/PluginHost.vue'
import PluginIcon from '../plugin/PluginIcon.vue'

import { getEntryPoints, snapshot } from '../plugin/registry.js'
import { getCurrentUser } from '@nextcloud/auth'

export default {
	name: 'CospendSettingsDialog',

	components: {
		NcAppSettingsDialog,
		NcAppSettingsSection,
		PluginHost,
		PluginIcon,
		NcButton,
		NcTextField,
		NcLoadingIcon,
		NcSelect,
		NcInputField,
		NcFormBox,
		NcFormBoxSwitch,
		NcFormBoxButton,
		FileImportIcon,
		FolderOutlineIcon,
		InformationOutlineIcon,
		SortIcon,
		CogIcon,
	},

	emits: ['update-max-precision'],

	data() {
		return {
			showSettings: false,
			cospend: OCA.Cospend.state,
			outputDir: OCA.Cospend.state.outputDirectory as string || '/',
			pageIsPublic: OCA.Cospend.state.pageIsPublic,
			sortOrder: OCA.Cospend.state.sortOrder || 'name',
			memberOrder: OCA.Cospend.state.memberOrder || 'name',
			dateFormat: OCA.Cospend.state.dateFormat || 'locale',
			maxPrecision: OCA.Cospend.state.maxPrecision as number || 2,
			hideOwnBalance: OCA.Cospend.state.hideOwnBalance as boolean ?? false,
			useTime: OCA.Cospend.state.useTime as boolean ?? true,
			showMyBalance: OCA.Cospend.state.showMyBalance as boolean ?? false,
			importingProject: false,
			importingSWProject: false,
			cospendVersion: OC.getCapabilities()?.cospend?.version || '??',
			sortOrderOptions: {
				name: {
					value: 'name',
					label: t('cospend', 'Name'),
				},
				change: {
					value: 'change',
					label: t('cospend', 'Last activity'),
				},
			},
			memberOrderOptions: {
				name: {
					value: 'name',
					label: t('cospend', 'Name'),
				},
				balance: {
					value: 'balance',
					label: t('cospend', 'Balance'),
				},
			},
			dateFormatOptions: {
				locale: {
					value: 'locale',
					label: t('cospend', 'Follow my account locale'),
				},
				'DD/MM/YYYY': {
					value: 'DD/MM/YYYY',
					label: 'DD/MM/YYYY',
				},
				'DD.MM.YYYY': {
					value: 'DD.MM.YYYY',
					label: 'DD.MM.YYYY',
				},
				'MM/DD/YYYY': {
					value: 'MM/DD/YYYY',
					label: 'MM/DD/YYYY',
				},
				'YYYY-MM-DD': {
					value: 'YYYY-MM-DD',
					label: 'YYYY-MM-DD',
				},
			},
		}
	},

	computed: {
		pluginSettingsSections() {
			return getEntryPoints('settingsSection')
		},
		pluginContext() {
			const pageIsPublic = !!OCA.Cospend.state.pageIsPublic
			let user = null
			if (!pageIsPublic) {
				const u = getCurrentUser()
				user = u ? { uid: u.uid, displayName: u.displayName } : null
			}
			return {
				user,
				pageIsPublic,
				projects: snapshot(OCA.Cospend.state.projects),
				members: snapshot(OCA.Cospend.state.members),
				project: null,
				accessLevel: null,
				member: null,
				bill: null,
			}
		},
		selectedSortOrder(): object {
			return this.sortOrderOptions[this.sortOrder as keyof typeof this.sortOrderOptions] ?? this.sortOrderOptions.name
		},
		selectedMemberOrder(): object {
			return this.memberOrderOptions[this.memberOrder as keyof typeof this.memberOrderOptions] ?? this.memberOrderOptions.name
		},
		selectedDateFormat(): object {
			return this.dateFormatOptions[this.dateFormat as keyof typeof this.dateFormatOptions] ?? this.dateFormatOptions.locale
		},
	},

	mounted() {
		subscribe('cospend:show-settings', this.handleShowSettings)
	},

	beforeUnmount() {
		unsubscribe('cospend:show-settings', this.handleShowSettings)
	},

	methods: {
		handleShowSettings(): void {
			this.showSettings = true
		},

		onOutputDirClick(): void {
			void import('@nextcloud/dialogs').then(({ getFilePickerBuilder, FilePickerType }) => {
				const picker = getFilePickerBuilder(t('cospend', 'Choose where to write output files (stats, settlement, export)'))
					.setMultiSelect(false)
					.setType(FilePickerType.Choose)
					.addMimeTypeFilter('httpd/unix-directory')
					.allowDirectories()
					.startAt(this.outputDir)
					.addButton({
						label: t('cospend', 'Pick current directory'),
						variant: 'primary',
						callback: (nodes) => {
							const node = nodes[0]
							let path = node.path
							if (path === '') {
								path = '/'
							}
							path = path.replace(/^\/+/, '/')
							this.outputDir = path
							emit('cospend:save-option', { key: 'outputDirectory', value: path })
						},
					})
					.build()
				picker.pick()
				/*
				.then(async (path) => {
					console.debug('aaaaaaaaaaaaa', path)
					if (path === '') {
						path = '/'
					}
					path = path.replace(/^\/+/, '/')
					this.outputDir = path
					emit('cospend:save-option', { key: 'outputDirectory', value: path })
				})
				*/
			})
		},
		resetOutputDir(): void {
			this.outputDir = '/'
			emit('cospend:save-option', { key: 'outputDirectory', value: '/' })
		},
		onSortOrderChange(): void {
			emit('cospend:save-option', { key: 'sortOrder', value: this.sortOrder })
			this.cospend.sortOrder = this.sortOrder
		},
		onMemberOrderChange(): void {
			emit('cospend:save-option', { key: 'memberOrder', value: this.memberOrder })
			this.cospend.memberOrder = this.memberOrder
		},
		onMaxPrecisionChange(): void {
			emit('cospend:save-option', { key: 'maxPrecision', value: this.maxPrecision })
			this.cospend.maxPrecision = this.maxPrecision
			this.$emit('update-max-precision')
		},
		onCheckboxChange(checked: boolean, key: string): void {
			emit('cospend:save-option', { key, value: checked ? '1' : '0' })
			this.cospend[key] = checked
		},
		onDateFormatChange(): void {
			emit('cospend:save-option', { key: 'dateFormat', value: this.dateFormat })
			this.cospend.dateFormat = this.dateFormat
		},
		onImportClick(): void {
			importCospendProject(() => {
				this.importingProject = true
			}, (data: any) => {
				emit('cospend:project-imported', data)
				showSuccess(t('cospend', 'Project imported'))
			}, () => {
				this.importingProject = false
			})
		},
		onImportSWClick(): void {
			importSWProject(() => {
				this.importingSWProject = true
			}, (data: any) => {
				emit('cospend:project-imported', data)
				showSuccess(t('cospend', 'Project imported'))
			}, () => {
				this.importingSWProject = false
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.wrapper {
	overflow-y: scroll;
	padding: 20px;
}

button {
	display: inline-flex;
	align-items: center;
	.label {
		padding-left: 8px;
	}
}

a.external {
	display: flex;
	align-items: center;
	> * {
		margin: 0 2px 0 2px;
	}
}

.app-settings-section {
	&.last {
		margin-bottom: 0;
	}
	&__title {
		overflow: hidden;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	&__hint {
		color: var(--color-text-lighter);
		padding: 8px 0;
	}
	&__input {
		width: 100%;
	}

	.shortcut-description {
		width: calc(100% - 160px);
	}

	.infos {
		display: flex;
		flex-direction: column;
		gap: 2px;
	}
	.about {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
}

:deep(.cospend-settings-dialog .modal-container) {
	display: flex !important;
}
</style>
