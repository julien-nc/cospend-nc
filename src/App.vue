<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="cospend">
		<CospendNavigation
			:projects="projects"
			:selected-project-id="currentProjectId"
			:selected-member-id="selectedMemberId"
			:trashbin-enabled="trashbinEnabled"
			:pending-invitations="pendingInvitations"
			:unreachable-projects="unreachableFederatedProject"
			:loading="projectsLoading" />
		<NcAppContent
			:list-max-width="isSidebarOpen ? 40 : 50"
			:list-min-width="isSidebarOpen ? 30 : 20"
			:list-size="isSidebarOpen ? 30 : 20"
			:show-details="shouldShowDetails"
			@update:showDetails="showList">
			<template #list>
				<div v-if="mode === 'plugin' && pluginListView" class="plugin-list-pane">
					<PluginHost
						:tag="pluginListView"
						:plugin-id="pluginView.pluginId"
						:project-id="pluginView.projectId"
						:plugin-context="pluginContext" />
				</div>
				<BillList
					v-if="showBillList"
					ref="billList"
					:loading="billsLoading"
					:project-id="currentProjectId"
					:total-bill-number="totalBillNumber"
					:bills="currentBills"
					:selected-bill-id="selectedBillId"
					:edition-access="editionAccess"
					:trashbin-enabled="trashbinEnabled"
					:selected-category-id-filter="selectedCategoryFilter"
					:selected-payment-mode-id-filter="selectedPaymentModeFilter"
					:selected-member-id-filter="selectedMemberFilter"
					@reset-filters="onResetFilters"
					@set-category-filter="onSetCategoryFilter"
					@set-paymentmode-filter="onSetPaymentModeFilter"
					@set-member-filter="onSetMemberFilter"
					@load-more-bills="loadMoreBills"
					@items-deleted="onBillsDeleted"
					@multi-bill-edit="onMultiBillEdit"
					@reset-selection="onResetSelection"
					@duplicate-bill="onDuplicateBill"
					@new-bill-clicked="onNewBillClicked"
					@move-bill-clicked="onMoveBillClicked" />
			</template>
			<div class="content-details-wrapper">
				<PluginHost
					v-if="mode === 'plugin' && pluginView"
					:tag="pluginView.view"
					:plugin-id="pluginView.pluginId"
					:project-id="pluginView.projectId"
					:plugin-context="pluginContext" />
				<BillForm
					v-if="currentBill !== null && mode === 'edition'"
					:bill="currentBill"
					:members="currentMembers"
					:edition-access="editionAccess"
					@bill-created="onBillCreated"
					@bill-saved="onBillSaved"
					@custom-bills-created="onCustomBillsCreated"
					@perso-bills-created="onPersoBillsCreated"
					@duplicate-bill="onDuplicateBill"
					@repeat-bill-now="onRepeatBillNow" />
				<StatisticsContentDetails
					v-if="mode === 'stats'"
					:project-id="currentProjectId" />
				<ProjectSettlement
					v-else-if="mode === 'settle'"
					:project-id="currentProjectId"
					@auto-settled="onAutoSettled" />
				<NcEmptyContent v-show="showProjectEmptyContent"
					class="central-empty-content"
					:name="t('cospend', 'What do you want to do?')"
					:title="t('cospend', 'What do you want to do?')"
					:description="t('cospend', 'These actions are also available in the sidebar project context menu.')">
					<template #icon>
						<CospendIcon />
					</template>
				</NcEmptyContent>
				<div v-show="showProjectEmptyContent"
					class="project-actions">
					<NcButton v-if="currentProjectHasOneMember"
						@click="onNewBillClicked(null)">
						<template #icon>
							<PlusIcon />
						</template>
						{{ t('cospend', 'Create a bill') }}
					</NcButton>
					<NcButton
						@click="onDetailClicked(currentProjectId)">
						<template #icon>
							<CogIcon />
						</template>
						{{ t('cospend', 'Show project settings') }}
					</NcButton>
					<NcButton v-if="!cospend.pageIsPublic && currentProjectId && !isCurrentProjectFederated"
						@click="onShareClicked(currentProjectId)">
						<template #icon>
							<ShareVariantIcon />
						</template>
						{{ t('cospend', 'Share the project') }}
					</NcButton>
					<NcButton
						@click="onTrashbinClicked(currentProjectId)">
						<template #icon>
							<DeleteVariantIcon />
						</template>
						{{ trashbinEnabled ? t('cospend', 'Close the trash bin') : t('cospend', 'Show the trash bin') }}
					</NcButton>
					<NcButton
						@click="onStatsClicked(currentProjectId)">
						<template #icon>
							<ChartLineIcon />
						</template>
						{{ t('cospend', 'Show project statistics') }}
					</NcButton>
					<NcButton
						@click="onSettleClicked(currentProjectId)">
						<template #icon>
							<ReimburseIcon />
						</template>
						{{ t('cospend', 'Show project settlement plan') }}
					</NcButton>
				</div>
				<NcEmptyContent v-show="mode === 'normal' && !currentProjectId"
					class="central-empty-content"
					:name="t('cospend', 'Select a project')"
					:title="t('cospend', 'Select a project')">
					<template #icon>
						<CospendIcon />
					</template>
				</NcEmptyContent>
				<div @click="() => {}" />
			</div>
		</NcAppContent>
		<NcModal v-if="pluginModalView"
			size="normal"
			@close="closePluginModal">
			<PluginHost
				:tag="pluginModalView.view"
				:plugin-id="pluginModalView.pluginId"
				:project-id="pluginModalView.projectId"
				:plugin-context="pluginContext" />
		</NcModal>
		<NcModal v-if="showMoveModal"
			size="normal"
			@close="showMoveModal = false">
			<MoveToProjectList
				:bill="billToMove"
				:project-id="currentProjectId" />
		</NcModal>
		<CospendSettingsDialog
			@update-max-precision="onUpdateMaxPrecision" />
		<CospendAppSidebar
			v-if="currentProjectId"
			ref="sidebar"
			:project-id="currentProjectId"
			:bills="currentBills"
			:members="currentMembers"
			:open="currentProjectId && isSidebarOpen"
			:active-tab="activeSidebarTab"
			@update:open="onSidebarUpdateOpen"
			@active-changed="onActiveSidebarTabChanged"
			@close="isSidebarOpen = false"
			@project-edited="onProjectEdited"
			@user-added="onNewMember"
			@new-member="onNewMember"
			@export-clicked="onExportClicked"
			@paymentmode-deleted="onPaymentModeDeleted"
			@category-deleted="onCategoryDeleted" />
	</NcContent>
</template>

<script>
import DeleteVariantIcon from 'vue-material-design-icons/DeleteVariant.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import ShareVariantIcon from 'vue-material-design-icons/ShareVariant.vue'
import ChartLineIcon from 'vue-material-design-icons/ChartLine.vue'
import CogIcon from 'vue-material-design-icons/Cog.vue'

import ReimburseIcon from './components/icons/ReimburseIcon.vue'
import CospendIcon from './components/icons/CospendIcon.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcModal from '@nextcloud/vue/components/NcModal'

import isMobile from './mixins/isMobile.js'

import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import { subscribe, unsubscribe, emit } from '@nextcloud/event-bus'
import { formatDateIso, nowUnix } from './utils/dateFormat.js'
import {
	showSuccess,
	showError,
	showWarning,
	showInfo,
} from './toast.js'
import { defineAsyncComponent } from 'vue'

import * as network from './network.js'
import * as constants from './constants.js'
import { rgbObjToHex, slugify, getErrorMessage } from './utils.js'
import { findEntryPoint, snapshot, pickFields, EDITABLE_BILL_FIELDS, EDITABLE_MEMBER_FIELDS } from './plugin/registry.js'

export default {
	name: 'App',
	components: {
		CospendNavigation: defineAsyncComponent(() => import('./components/CospendNavigation.vue')),
		CospendSettingsDialog: defineAsyncComponent(() => import('./components/CospendSettingsDialog.vue')),
		BillList: defineAsyncComponent(() => import('./BillList.vue')),
		BillForm: defineAsyncComponent(() => import('./BillForm.vue')),
		StatisticsContentDetails: defineAsyncComponent(() => import('./components/statistics/StatisticsContentDetails.vue')),
		ProjectSettlement: defineAsyncComponent(() => import('./ProjectSettlement.vue')),
		CospendAppSidebar: defineAsyncComponent(() => import('./components/CospendAppSidebar.vue')),
		MoveToProjectList: defineAsyncComponent(() => import('./components/MoveToProjectList.vue')),
		PluginHost: defineAsyncComponent(() => import('./plugin/PluginHost.vue')),
		NcContent: defineAsyncComponent(() => import('@nextcloud/vue/components/NcContent')),
		NcAppContent: defineAsyncComponent(() => import('@nextcloud/vue/components/NcAppContent')),
		NcEmptyContent,
		NcButton,
		NcModal,
		ReimburseIcon,
		CospendIcon,
		PlusIcon,
		CogIcon,
		ShareVariantIcon,
		ChartLineIcon,
		DeleteVariantIcon,
	},
	mixins: [isMobile],
	provide() {
		return {
			isCurrentProjectFederated: () => this.isCurrentProjectFederated,
		}
	},
	data() {
		return {
			mode: 'normal',
			trashbinEnabled: false,
			cospend: OCA.Cospend.state,
			projects: {},
			bills: {},
			billLists: {},
			members: {},
			projectsLoading: false,
			billsLoading: false,
			currentBill: null,
			filterQuery: null,
			selectedCategoryFilter: null,
			selectedPaymentModeFilter: null,
			selectedMemberFilter: null,
			isSidebarOpen: false,
			activeSidebarTab: 'sharing',
			selectedMemberId: null,
			showMoveModal: false,
			billToMove: null,
			pendingInvitations: [],
			unreachableFederatedProject: [],
			// plugin system: the currently active plugin view (content display)
			pluginView: null,
			// plugin system: the currently open plugin dialog (modal display)
			pluginModalView: null,
			// plugin system: whether the mobile layout currently shows the plugin's list view
			pluginListVisible: false,
		}
	},
	computed: {
		shouldShowDetails() {
			if (this.mode === 'plugin') {
				if (this.pluginListView && this.pluginListVisible) {
					return false
				}
				return true
			}
			return (this.currentBill && this.currentBill !== null) || !['edition', 'normal'].includes(this.mode)
		},
		pluginListView() {
			return (this.mode === 'plugin' && this.pluginView) ? this.pluginView.listView : null
		},
		showBillList() {
			return !!this.currentProjectId && !this.pluginListView
		},
		showProjectEmptyContent() {
			return this.currentProjectId
				&& (this.mode === 'normal'
					|| (this.mode === 'edition' && this.currentBill === null))
		},
		currentProjectId() {
			return this.cospend.currentProjectId
		},
		currentProject() {
			return this.projects[this.cospend.currentProjectId]
		},
		isCurrentProjectFederated() {
			return this.currentProject?.federated === true
		},
		selectedBillId() {
			return (this.currentBill !== null) ? this.currentBill.id : -1
		},
		currentBills() {
			if (this.currentProjectId && this.currentProjectId in this.billLists) {
				const result = this.billLists[this.currentProjectId]
				// not necessary anymore because we only get what we want from the server
				// by including filters in the query
				/*
				if (this.selectedMemberId) {
					result = result.filter(b => b.payer_id === this.selectedMemberId)
				}
				if (this.selectedCategoryFilter !== null) {
					const filterCatId = this.selectedCategoryFilter
					result = result.filter(b => b.categoryid === filterCatId)
				}
				if (this.selectedPaymentModeFilter !== null) {
					const filterPmId = this.selectedPaymentModeFilter
					result = result.filter(b => b.paymentmodeid === filterPmId)
				}
				if (this.filterQuery) {
					result = this.getFilteredBills(result)
				}
				*/
				return result
			}
			return []
		},
		currentMembers() {
			return (this.currentProjectId && this.currentProjectId in this.members)
				? this.members[this.currentProjectId]
				: {}
		},
		currentProjectHasOneMember() {
			return Object.keys(this.currentMembers).length > 0
		},
		editionAccess() {
			return this.currentProjectId && this.projects[this.currentProjectId].myaccesslevel >= constants.ACCESS.PARTICIPANT
		},
		defaultPayerId() {
			let payerId = -1
			const members = this.members[this.currentProjectId]
			if (members && Object.keys(members).length > 0) {
				for (const mid in members) {
					if (members[mid].activated) {
						payerId = mid
						break
					}
				}
				if (!this.cospend.pageIsPublic) {
					let member
					for (const mid in members) {
						member = members[mid]
						if (member.userid === getCurrentUser().uid) {
							payerId = member.id
							break
						}
					}
				}
			}
			return payerId
		},
		totalBillNumber() {
			return this.trashbinEnabled
				? this.currentProject.nb_trashbin_bills || 0
				: this.currentProject.nb_bills || 0
		},
		pluginContext() {
			const view = this.pluginModalView ?? (this.mode === 'plugin' ? this.pluginView : null)
			if (!view) {
				return null
			}
			const pageIsPublic = !!this.cospend.pageIsPublic
			let user = null
			if (!pageIsPublic) {
				const u = getCurrentUser()
				user = u ? { uid: u.uid, displayName: u.displayName } : null
			}
			const projects = snapshot(this.projects)
			const members = snapshot(this.members)
			const context = {
				user,
				pageIsPublic,
				projects,
				members,
				project: null,
				accessLevel: null,
				member: null,
				bill: null,
			}
			if (view.projectId && this.projects[view.projectId]) {
				context.project = projects[view.projectId]
				context.accessLevel = this.projects[view.projectId].myaccesslevel
			}
			if (view.memberId !== null && view.projectId) {
				context.member = members[view.projectId]?.[view.memberId] ?? null
			}
			if (view.billId !== null && view.projectId) {
				const bill = this.bills[view.projectId]?.[view.billId]
					?? (this.billLists[view.projectId] ?? []).find((b) => b.id === view.billId)
				context.bill = bill ? snapshot(bill) : null
			}
			return context
		},
	},
	watch: {
		// plugin system: notify plugins when their view is closed by a mode change
		mode(newMode, oldMode) {
			if (oldMode === 'plugin' && newMode !== 'plugin' && this.pluginView) {
				this.emitViewActive(this.pluginView, false)
				this.pluginView = null
			}
		},
	},
	created() {
		this.getProjects()
	},
	mounted() {
		subscribe('nextcloud:unified-search:search', this.filter)
		subscribe('cospend:bill-search', this.filter)
		subscribe('nextcloud:unified-search:reset', this.cleanSearch)

		subscribe('cospend:project-clicked', this.onProjectClicked)
		subscribe('cospend:select-project', this.onProjectClicked)
		subscribe('cospend:delete-project', this.onDeleteProject)
		subscribe('cospend:archive-project', this.onArchiveProject)
		subscribe('cospend:deselect-project', this.deselectProject)
		subscribe('cospend:project-imported', this.onProjectImported)
		subscribe('cospend:stats-clicked', this.onStatsClicked)
		subscribe('cospend:settle-clicked', this.onSettleClicked)
		subscribe('cospend:detail-clicked', this.onDetailClicked)
		subscribe('cospend:share-clicked', this.onShareClicked)
		subscribe('cospend:new-member-clicked', this.onNewMemberClicked)
		subscribe('cospend:member-edited', this.onMemberEdited)
		subscribe('cospend:member-click', this.onNavMemberClick)
		subscribe('cospend:create-project', this.onCreateProject)
		subscribe('cospend:save-option', this.onSaveOption)
		subscribe('cospend:restore-bill', this.onRestoreBill)
		subscribe('cospend:restore-bills', this.onRestoreBills)
		subscribe('cospend:delete-bill', this.onDeleteBill)
		subscribe('cospend:bill-moved', this.onBillMoved)
		subscribe('cospend:bill-clicked', this.onBillClicked)

		subscribe('cospend:trashbin-clicked', this.onTrashbinClicked)
		subscribe('cospend:close-trashbin', this.onCloseTrashbinClicked)
		subscribe('cospend:clear-trashbin-clicked', this.onClearTrashBinClicked)

		subscribe('cospend:add-project', this.addProject)
		subscribe('cospend:remove-pending-invitation', this.removePendingInvitation)
		subscribe('cospend:remove-project', this.removeProject)
		subscribe('cospend:remove-unreachable-project', this.removeUnreachableProject)

		// plugin system: entry point activation events (plugin → Cospend)
		subscribe('cospend:plugin-navitem-clicked', this.onPluginNavItemClicked)
		subscribe('cospend:plugin-create-project-action', this.onPluginCreateProjectAction)
		subscribe('cospend:plugin-project-action', this.onPluginProjectAction)
		subscribe('cospend:plugin-member-action', this.onPluginMemberAction)
		subscribe('cospend:plugin-bill-action', this.onPluginBillAction)
		subscribe('cospend:plugin-billlist-action', this.onPluginBillListAction)
		// plugin system: plugin-only action events
		subscribe('cospend:close-plugin-view', this.onPluginCloseView)
		subscribe('cospend:show-plugin-details', this.onPluginShowDetails)
		subscribe('cospend:refresh-project', this.onPluginRefreshProject)
		// plugin system: action events shared with Cospend's own UI
		// (cospend:select-project, cospend:deselect-project, cospend:archive-project,
		// cospend:create-project, cospend:delete-bill are subscribed above,
		// along with Cospend's own emitters)
		subscribe('cospend:create-bill', this.onCreateBill)
		subscribe('cospend:save-member', this.onSaveMember)
		subscribe('cospend:save-bill', this.onSaveBill)
		subscribe('cospend:delete-member', this.onDeleteMember)
	},
	beforeUnmount() {
		unsubscribe('nextcloud:unified-search:search', this.filter)
		unsubscribe('cospend:bill-search', this.filter)
		unsubscribe('nextcloud:unified-search:reset', this.cleanSearch)

		unsubscribe('cospend:project-clicked', this.onProjectClicked)
		unsubscribe('cospend:select-project', this.onProjectClicked)
		unsubscribe('cospend:delete-project', this.onDeleteProject)
		unsubscribe('cospend:archive-project', this.onArchiveProject)
		unsubscribe('cospend:deselect-project', this.deselectProject)
		unsubscribe('cospend:project-imported', this.onProjectImported)
		unsubscribe('cospend:stats-clicked', this.onStatsClicked)
		unsubscribe('cospend:settle-clicked', this.onSettleClicked)
		unsubscribe('cospend:detail-clicked', this.onDetailClicked)
		unsubscribe('cospend:share-clicked', this.onShareClicked)
		unsubscribe('cospend:new-member-clicked', this.onNewMemberClicked)
		unsubscribe('cospend:member-edited', this.onMemberEdited)
		unsubscribe('cospend:member-click', this.onNavMemberClick)
		unsubscribe('cospend:create-project', this.onCreateProject)
		unsubscribe('cospend:save-option', this.onSaveOption)
		unsubscribe('cospend:restore-bill', this.onRestoreBill)
		unsubscribe('cospend:restore-bills', this.onRestoreBills)
		unsubscribe('cospend:delete-bill', this.onDeleteBill)
		unsubscribe('cospend:bill-moved', this.onBillMoved)
		unsubscribe('cospend:bill-clicked', this.onBillClicked)

		unsubscribe('cospend:trashbin-clicked', this.onTrashbinClicked)
		unsubscribe('cospend:close-trashbin', this.onCloseTrashbinClicked)
		unsubscribe('cospend:clear-trashbin-clicked', this.onClearTrashBinClicked)

		unsubscribe('cospend:add-project', this.addProject)
		unsubscribe('cospend:remove-pending-invitation', this.removePendingInvitation)
		unsubscribe('cospend:remove-project', this.removeProject)
		unsubscribe('cospend:remove-unreachable-project', this.removeUnreachableProject)

		// plugin system: entry point activation events (plugin → Cospend)
		unsubscribe('cospend:plugin-navitem-clicked', this.onPluginNavItemClicked)
		unsubscribe('cospend:plugin-create-project-action', this.onPluginCreateProjectAction)
		unsubscribe('cospend:plugin-project-action', this.onPluginProjectAction)
		unsubscribe('cospend:plugin-member-action', this.onPluginMemberAction)
		unsubscribe('cospend:plugin-bill-action', this.onPluginBillAction)
		unsubscribe('cospend:plugin-billlist-action', this.onPluginBillListAction)
		// plugin system: plugin-only action events
		unsubscribe('cospend:close-plugin-view', this.onPluginCloseView)
		unsubscribe('cospend:show-plugin-details', this.onPluginShowDetails)
		unsubscribe('cospend:refresh-project', this.onPluginRefreshProject)
		// plugin system: action events shared with Cospend's own UI
		// (no double unsubscribe for the events subscribed above,
		// see the comment in mounted())
		unsubscribe('cospend:create-bill', this.onCreateBill)
		unsubscribe('cospend:save-member', this.onSaveMember)
		unsubscribe('cospend:save-bill', this.onSaveBill)
		unsubscribe('cospend:delete-member', this.onDeleteMember)
	},
	methods: {
		// ===== plugin system =====
		/**
		 * Report a plugin view activation/deactivation on the event bus.
		 *
		 * @param {object} view the affected plugin view
		 * @param {boolean} active whether the view became active or was closed
		 */
		emitViewActive(view, active) {
			emit('cospend:app-view-changed', {
				pluginId: view.pluginId,
				entryPointId: view.entryPointId,
				projectId: view.projectId,
				active,
			})
		},
		activatePluginView(view) {
			this.pluginListVisible = false
			const previousModal = this.pluginModalView
			const previousView = this.mode === 'plugin' ? this.pluginView : null
			if (view.display === 'modal') {
				this.pluginModalView = view
			} else {
				this.pluginModalView = null
				this.pluginView = view
				if (this.mode !== 'plugin') {
					this.mode = 'plugin'
				}
			}
			// a replaced view is closed before the new one is announced as active;
			// re-activating the same entry point only re-announces it as active
			if (previousView && view.display !== 'modal'
				&& (previousView.pluginId !== view.pluginId || previousView.entryPointId !== view.entryPointId)) {
				this.emitViewActive(previousView, false)
			}
			if (previousModal && (view.display !== 'modal'
				|| previousModal.pluginId !== view.pluginId || previousModal.entryPointId !== view.entryPointId)) {
				this.emitViewActive(previousModal, false)
			}
			this.emitViewActive(view, true)
		},
		closePluginModal() {
			const view = this.pluginModalView
			this.pluginModalView = null
			if (view) {
				this.emitViewActive(view, false)
			}
		},
		selectPluginTargetProject(projectId) {
			if (projectId && this.currentProjectId !== projectId && this.projects[projectId]) {
				this.selectProject(projectId, true, true)
			}
		},
		onPluginNavItemClicked({ pluginId, entryPointId }) {
			const found = findEntryPoint(pluginId, 'navItem', entryPointId)
			if (!found) {
				return
			}
			// app-level views are not tied to a project: deselect the current one
			if (this.cospend.currentProjectId) {
				this.deselectProject()
			}
			this.activatePluginView({
				pluginId,
				type: 'navItem',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: 'content',
				projectId: null,
				memberId: null,
				billId: null,
			})
		},
		onPluginCreateProjectAction({ pluginId, entryPointId }) {
			const found = findEntryPoint(pluginId, 'createProjectAction', entryPointId)
			if (!found) {
				return
			}
			// app-level views are not tied to a project: deselect the current one
			if (this.cospend.currentProjectId) {
				this.deselectProject()
			}
			this.activatePluginView({
				pluginId,
				type: 'createProjectAction',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: found.ep.display,
				projectId: null,
				memberId: null,
				billId: null,
			})
		},
		onPluginProjectAction({ pluginId, entryPointId, projectId }) {
			const found = findEntryPoint(pluginId, 'projectAction', entryPointId)
			if (!found) {
				return
			}
			this.selectPluginTargetProject(projectId)
			this.activatePluginView({
				pluginId,
				type: 'projectAction',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: found.ep.display,
				projectId,
				memberId: null,
				billId: null,
			})
		},
		onPluginMemberAction({ pluginId, entryPointId, projectId, memberId }) {
			const found = findEntryPoint(pluginId, 'memberAction', entryPointId)
			if (!found) {
				return
			}
			this.selectPluginTargetProject(projectId)
			this.activatePluginView({
				pluginId,
				type: 'memberAction',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: found.ep.display,
				projectId,
				memberId,
				billId: null,
			})
		},
		onPluginBillAction({ pluginId, entryPointId, projectId, billId }) {
			const found = findEntryPoint(pluginId, 'billAction', entryPointId)
			if (!found) {
				return
			}
			this.selectPluginTargetProject(projectId)
			this.activatePluginView({
				pluginId,
				type: 'billAction',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: found.ep.display,
				projectId,
				memberId: null,
				billId,
			})
		},
		onPluginBillListAction({ pluginId, entryPointId, projectId }) {
			const found = findEntryPoint(pluginId, 'billListAction', entryPointId)
			if (!found) {
				return
			}
			this.selectPluginTargetProject(projectId)
			this.activatePluginView({
				pluginId,
				type: 'billListAction',
				entryPointId,
				view: found.ep.view,
				listView: found.ep.listView,
				display: found.ep.display,
				projectId,
				memberId: null,
				billId: null,
			})
		},
		onPluginCloseView({ pluginId, entryPointId }) {
			if (this.pluginModalView?.pluginId === pluginId
				&& (entryPointId === undefined || this.pluginModalView.entryPointId === entryPointId)) {
				this.closePluginModal()
				return
			}
			if (this.mode === 'plugin'
				&& this.pluginView?.pluginId === pluginId
				&& (entryPointId === undefined || this.pluginView.entryPointId === entryPointId)) {
				// leaving the plugin mode makes the mode watcher close the view
				this.mode = 'normal'
			}
		},
		onPluginShowDetails({ pluginId, entryPointId }) {
			if (this.mode === 'plugin'
				&& this.pluginView?.pluginId === pluginId
				&& (entryPointId === undefined || this.pluginView.entryPointId === entryPointId)) {
				// on mobile, switch back from the plugin's list pane to its main view
				this.pluginListVisible = false
			}
		},
		onPluginRefreshProject({ projectId, includeBills = false, onDone }) {
			if (!projectId) {
				return
			}
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone ?? null, projectId)
				return
			}
			if (includeBills && projectId === this.cospend.currentProjectId) {
				// getBills also refreshes project info, and respects the current
				// member/category/payment-mode/search filters and trashbin mode
				this.getBills(projectId, null, false, this.trashbinEnabled)
			} else {
				this.updateProjectInfo(projectId)
			}
			this.notifyActionDone(onDone, { ok: true, projectId }, null, null)
		},
		/**
		 * Report the outcome of an action event.
		 * When the payload carries an `onDone` callback, the result is delivered to it
		 * and no toast is shown: the emitting plugin owns the feedback. Otherwise the
		 * outcome falls back to the classic success/error toast.
		 *
		 * @param {?(result: object) => void} onDone the `onDone` callback of the payload, if any
		 * @param {object} result `{ ok, projectId?, ... , error?, status? }`
		 * @param {?string} successText toast shown on success when there is no callback
		 * @param {?string} failureText toast shown on failure when there is no callback
		 */
		notifyActionDone(onDone, result, successText, failureText) {
			if (typeof onDone === 'function') {
				onDone(result)
				return
			}
			if (result.ok) {
				if (successText) {
					showSuccess(successText)
				}
			} else if (failureText) {
				showError(failureText)
			}
		},
		/**
		 * Report an unknown-project failure of an action event.
		 *
		 * @param {?(result: object) => void} onDone the `onDone` callback of the payload, if any
		 * @param {?string} projectId the target project id, when the event has one
		 */
		notifyUnknownProject(onDone, projectId) {
			const error = t('cospend', 'Unknown project: {id}', { id: projectId })
			this.notifyActionDone(onDone, { ok: false, projectId, error }, null, error)
		},
		/**
		 * Warn about the plugin-provided fields that are not part of the event
		 * contract and will be dropped instead of polluting the app state.
		 * The `id` key is always tolerated: it targets the object to act on and
		 * is never applied to the state fields.
		 *
		 * @param {object} object plugin-provided object
		 * @param {string[]} fields the allowed keys
		 * @param {string} event the action event name, for the warning message
		 */
		warnDroppedFields(object, fields, event) {
			if (!object || typeof object !== 'object') {
				return
			}
			const dropped = Object.keys(object).filter((key) => key !== 'id' && !fields.includes(key))
			if (dropped.length > 0) {
				console.warn(`[cospend] ${event}: ignoring unsupported field(s) ${dropped.join(', ')}`)
			}
		},
		onCreateBill({ projectId, bill, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			if (!bill || typeof bill !== 'object') {
				this.notifyActionDone(onDone, { ok: false, projectId, error: t('cospend', 'Invalid bill object') }, null, t('cospend', 'Invalid bill object'))
				return
			}
			this.warnDroppedFields(bill, EDITABLE_BILL_FIELDS, 'cospend:create-bill')
			const billData = pickFields(bill, EDITABLE_BILL_FIELDS)
			const req = {
				what: billData.what ?? '',
				comment: billData.comment ?? '',
				timestamp: billData.timestamp ?? nowUnix(),
				payer: billData.payer_id,
				payedFor: (Array.isArray(billData.owerIds) ? billData.owerIds : []).join(','),
				amount: billData.amount ?? 0,
				repeat: billData.repeat ?? 'n',
				repeatAllActive: billData.repeatallactive ? 1 : 0,
				repeatUntil: billData.repeatuntil ?? null,
				repeatFreq: billData.repeatfreq ? parseInt(billData.repeatfreq) : 1,
				paymentModeId: billData.paymentmodeid ?? 0,
				categoryId: billData.categoryid ?? 0,
			}
			network.createBill(projectId, req).then((response) => {
				const billId = response.data.ocs.data
				const createdBill = {
					...billData,
					id: billId,
					what: req.what,
					comment: req.comment,
					timestamp: req.timestamp,
					payer_id: req.payer,
					owerIds: Array.isArray(billData.owerIds) ? billData.owerIds : [],
					amount: req.amount,
					repeat: req.repeat,
					repeatallactive: req.repeatAllActive,
					repeatuntil: req.repeatUntil,
					repeatfreq: req.repeatFreq,
					paymentmodeid: req.paymentModeId,
					categoryid: req.categoryId,
				}
				this.addBillToState(projectId, createdBill)
				this.updateProjectInfo(projectId)
				this.notifyActionDone(onDone, { ok: true, projectId, billId }, t('cospend', 'Bill created'), null)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to create bill') + ': ' + message,
				)
			})
		},
		onSaveMember({ projectId, member, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			if (!member || typeof member !== 'object') {
				this.notifyActionDone(onDone, { ok: false, projectId, error: t('cospend', 'Invalid member object') }, null, t('cospend', 'Invalid member object'))
				return
			}
			const members = this.members[projectId] ?? {}
			if (member.id && members[member.id]) {
				this.warnDroppedFields(member, EDITABLE_MEMBER_FIELDS, 'cospend:save-member')
				this.saveMember(projectId, member.id, pickFields(member, EDITABLE_MEMBER_FIELDS), onDone)
			} else {
				this.createMember(projectId, member.name, member.userid ?? null, onDone)
			}
		},
		onSaveBill({ projectId, bill, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			if (!bill || typeof bill !== 'object') {
				this.notifyActionDone(onDone, { ok: false, projectId, error: t('cospend', 'Invalid bill object') }, null, t('cospend', 'Invalid bill object'))
				return
			}
			const existing = this.findBill(projectId, bill.id)
			if (!existing) {
				const error = t('cospend', 'Bill {id} not found in the displayed bill list', { id: bill.id })
				this.notifyActionDone(onDone, { ok: false, projectId, error }, null, error)
				return
			}
			this.warnDroppedFields(bill, EDITABLE_BILL_FIELDS, 'cospend:save-bill')
			const changes = pickFields(bill, EDITABLE_BILL_FIELDS)
			// a non-array owerIds would crash applyBillChanges()/editBill()
			if ('owerIds' in changes && !Array.isArray(changes.owerIds)) {
				delete changes.owerIds
			}
			const merged = { ...existing, ...changes }
			network.editBill(projectId, merged).then(() => {
				this.applyBillChanges(projectId, existing, merged)
				this.notifyActionDone(onDone, { ok: true, projectId, billId: bill.id }, t('cospend', 'Bill saved'), null)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to save bill') + ': ' + message,
				)
			})
		},
		onDeleteMember({ projectId, memberId, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			const member = this.members[projectId]?.[memberId]
			if (!member) {
				this.notifyActionDone(onDone, { ok: false, projectId, error: t('cospend', 'Unknown member') }, null, t('cospend', 'Unknown member'))
				return
			}
			// member deletion in Cospend is a deactivation, idempotent by design
			member.activated = false
			this.onMemberEdited({ projectId, memberId }, onDone, t('cospend', 'Member deactivated'))
		},
		// ===== end plugin system =====
		removeUnreachableProject(invitationId) {
			const index = this.unreachableFederatedProject.findIndex(i => i.id === invitationId)
			if (index !== -1) {
				this.unreachableFederatedProject.splice(index, 1)
			}
		},
		removePendingInvitation(invitationId) {
			const index = this.pendingInvitations.findIndex(i => i.id === invitationId)
			if (index !== -1) {
				this.pendingInvitations.splice(index, 1)
			}
		},
		onResetFilters() {
			this.selectedCategoryFilter = null
			this.selectedPaymentModeFilter = null
			this.selectedMemberFilter = null
			this.onFilterChange()
		},
		onSetCategoryFilter(catId) {
			this.selectedCategoryFilter = catId
			this.onFilterChange()
		},
		onSetPaymentModeFilter(pmId) {
			this.selectedPaymentModeFilter = pmId
			this.onFilterChange()
		},
		onSetMemberFilter(memberId) {
			this.selectedMemberFilter = memberId
			this.onFilterChange()
		},
		onFilterChange() {
			// deselect current bill
			this.currentBill = null
			// we load bills from scratch to make sure we get the correct total number of bills
			// and infinite scroll works fine
			this.getBills(this.cospend.currentProjectId, null, null, this.trashbinEnabled)
		},
		onNavMemberClick({ projectId, memberId }) {
			if (this.selectedMemberId === memberId) {
				this.selectedMemberId = null
			} else if (this.currentProjectId === projectId) {
				this.selectedMemberId = memberId
			}
			// deselect current bill
			this.currentBill = null
			// we load bills from scratch to make sure we get the correct total number of bills
			// and infinite scroll works fine
			this.getBills(this.cospend.currentProjectId, null, null, this.trashbinEnabled)
			console.debug('[cospend] click on nav member', memberId, 'new selected member', this.selectedMemberId)
		},
		onActiveSidebarTabChanged(newActive) {
			this.activeSidebarTab = newActive
		},
		onSidebarUpdateOpen(open) {
			this.isSidebarOpen = open
			this.activeSidebarTab = 'project-settings'
		},
		onDetailClicked(projectid) {
			const sameProj = this.cospend.currentProjectId === projectid
			if (this.cospend.currentProjectId !== projectid) {
				this.selectProject(projectid, true, true)
			}
			const sameTab = this.activeSidebarTab === 'project-settings'
			this.isSidebarOpen = (sameProj && sameTab) ? !this.isSidebarOpen : true
			this.activeSidebarTab = 'project-settings'
		},
		onShareClicked(projectid) {
			const sameProj = this.cospend.currentProjectId === projectid
			if (this.cospend.currentProjectId !== projectid) {
				this.selectProject(projectid, true, true)
			}
			const sameTab = this.activeSidebarTab === 'sharing'
			this.isSidebarOpen = (sameProj && sameTab) ? !this.isSidebarOpen : true
			this.activeSidebarTab = 'sharing'
		},
		filter({ query }) {
			this.filterQuery = query === '' ? null : query
			this.onFilterChange()
		},
		cleanSearch() {
			this.filterQuery = null
			this.onFilterChange()
		},
		getFilteredBills(billList) {
			// Make sure to escape user input before creating regex from it:
			const cleanQuery = this.filterQuery.replace(/[-[\]{}()*+?.,\\^$|#\s]/g, '\\$&')
			const regex = new RegExp(cleanQuery, 'i')
			if (isNaN(this.filterQuery)) {
				return billList.filter(bill => {
					return regex.test(bill.what) || regex.test(bill.comment)
				})
			} else {
				const queryNumber = parseFloat(this.filterQuery)
				const amountMin = queryNumber - 1.0
				const amountMax = queryNumber + 1.0
				return billList.filter(bill => {
					return regex.test(bill.what) || regex.test(bill.comment)
						|| (bill.amount >= amountMin && bill.amount <= amountMax)
				})
			}
		},
		cleanupBills() {
			const i0 = this.billLists[this.cospend.currentProjectId].findIndex((bill) => { return bill.id === 0 })
			if (i0 !== -1) {
				this.billLists[this.cospend.currentProjectId].splice(i0, 1)
			}
		},
		isKnownProject(projectId) {
			return !!projectId && this.projects[projectId] !== undefined
		},
		findBill(projectId, billId) {
			return this.bills[projectId]?.[billId]
				?? (this.billLists[projectId] ?? []).find((b) => b.id === billId)
				?? null
		},
		addBillToState(projectId, bill) {
			if (this.bills[projectId]) {
				this.bills[projectId][bill.id] = bill
			}
			if (this.billLists[projectId]) {
				this.billLists[projectId].unshift(bill)
			}
			if (this.projects[projectId]) {
				this.projects[projectId].nb_bills++
			}
		},
		removeBillFromState(projectId, billId) {
			const billList = this.billLists[projectId]
			const index = billList?.findIndex((b) => b.id === billId) ?? -1
			if (index !== -1) {
				billList.splice(index, 1)
			}
			if (this.bills[projectId]) {
				delete this.bills[projectId][billId]
			}
			if (this.currentBill?.id === billId) {
				this.currentBill = null
			}
			this.updateProjectInfo(projectId)
		},
		applyBillChanges(projectId, existing, changes, updateProjectInfo = true) {
			Object.assign(existing, changes)
			// this avoids having both bill objects sharing the same owerIds array (pseudo deep copy)
			existing.owerIds = [...(changes.owerIds ?? existing.owerIds)]
			if (updateProjectInfo) {
				this.updateProjectInfo(projectId)
			}
		},
		onBillCreated(bill, select, mode) {
			this.addBillToState(this.cospend.currentProjectId, bill)
			this.cleanupBills()
			if (select) {
				this.currentBill = bill
			}
			if (mode === 'normal') {
				this.updateProjectInfo(this.cospend.currentProjectId)
				if (!select) {
					this.currentBill = null
				}
			}
		},
		onMultiBillEdit(billIds, categoryid, paymentmodeid) {
			if (categoryid !== null) {
				billIds.forEach(id => {
					this.bills[this.cospend.currentProjectId][id].categoryid = categoryid
				})
			}
			if (paymentmodeid !== null) {
				billIds.forEach(id => {
					this.bills[this.cospend.currentProjectId][id].paymentmodeid = paymentmodeid
				})
			}
		},
		onRepeatBillNow(billId) {
			network.repeatBill(this.cospend.currentProjectId, billId).then((response) => {
				if (response.data.ocs.data.length > 0) {
					this.getBills(this.cospend.currentProjectId, billId)
					showSuccess(n('cospend', '{nb} bill was created', '{nb} bills were created', response.data.ocs.data.length, { nb: response.data.ocs.data.length }))
					// this.currentBill = null
				} else {
					showInfo(t('cospend', 'Nothing to repeat'))
				}
			}).catch((error) => {
				console.error(error)
			})
		},
		onDuplicateBill(bill) {
			this.onNewBillClicked(bill)
		},
		onBillSaved(bill, changedBill, updateProjectInfo = true) {
			this.applyBillChanges(this.cospend.currentProjectId, bill, changedBill, updateProjectInfo)
		},
		onCustomBillsCreated() {
			this.currentBill = null
			this.updateProjectInfo(this.cospend.currentProjectId)
		},
		onPersoBillsCreated() {
			this.currentBill = null
			this.updateProjectInfo(this.cospend.currentProjectId)
		},
		onResetSelection() {
			this.currentBill = null
		},
		onDeleteBill({ projectId, billId, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			const bill = this.findBill(projectId, billId)
			if (!bill) {
				const error = t('cospend', 'Bill {id} not found in the displayed bill list', { id: billId })
				this.notifyActionDone(onDone, { ok: false, projectId, error }, null, error)
				return
			}
			if (bill.id === 0) {
				// unsaved bill: just remove it from the state
				this.removeBillFromState(projectId, billId)
				this.notifyActionDone(onDone, { ok: true, projectId, billId }, null, null)
				return
			}
			network.deleteBill(projectId, bill).then(() => {
				this.removeBillFromState(projectId, billId)
				this.notifyActionDone(onDone, { ok: true, projectId, billId }, t('cospend', 'Bill deleted'), null)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to delete bill') + ': ' + message,
				)
			})
		},
		onBillsDeleted(billIds) {
			const billList = this.billLists[this.cospend.currentProjectId]
			billIds.forEach(id => {
				const index = billList.findIndex(bill => bill.id === id)
				billList.splice(index, 1)
			})
			this.updateProjectInfo(this.cospend.currentProjectId)
		},
		onRestoreBill({ projectId, billId, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			const bill = this.findBill(projectId, billId)
			if (!bill) {
				const error = t('cospend', 'Bill {id} not found in the displayed bill list', { id: billId })
				this.notifyActionDone(onDone, { ok: false, projectId, error }, null, error)
				return
			}
			network.restoreBill(projectId, bill).then(() => {
				this.removeBillFromState(projectId, billId)
				this.notifyActionDone(onDone, { ok: true, projectId, billId }, t('cospend', 'Bill restored'), null)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to restore bill') + ': ' + message,
				)
			})
		},
		onRestoreBills(billIds) {
			network.restoreBills(this.cospend.currentProjectId, billIds).then((response) => {
				showSuccess(t('cospend', 'Bills restored'))
				const billList = this.billLists[this.cospend.currentProjectId]
				billIds.forEach(id => {
					const index = billList.findIndex(bill => bill.id === id)
					billList.splice(index, 1)
				})
				this.updateProjectInfo(this.cospend.currentProjectId)
			}).catch((error) => {
				showError(
					t('cospend', 'Failed to delete bills')
					+ ': ' + getErrorMessage(error),
				)
			})
		},
		onProjectClicked({ projectId }) {
			if (!this.isKnownProject(projectId)) {
				showError(t('cospend', 'Unknown project: {id}', { id: projectId }))
				return
			}
			if (this.cospend.currentProjectId !== projectId) {
				this.trashbinEnabled = false
				this.selectProject(projectId, true, true)
			} else if (this.selectedMemberId !== null) {
				// click on current selected project: deselect member
				this.selectedMemberId = null
				// deselect current bill
				this.currentBill = null
				// we load bills from scratch to make sure we get the correct total number of bills
				// and infinite scroll works fine
				this.getBills(this.cospend.currentProjectId)
			} else if (this.mode === 'plugin') {
				// the project is already selected: leave any active plugin view
				this.mode = 'normal'
			}
		},
		onDeleteProject(projectId) {
			this.deleteProject(projectId)
		},
		onExportClicked(projectId, readable = false) {
			const projectName = this.projects[projectId].name
			const dateStr = formatDateIso(new Date())
			if (readable) {
				const filename = projectId + '_readable_' + dateStr + '.csv'
				network.exportProjectReadable(filename, projectId, projectName)
				return
			}
			const filename = projectId + '_' + dateStr + '.csv'
			network.exportProject(filename, projectId, projectName)
		},
		onStatsClicked(projectId) {
			if (this.cospend.currentProjectId !== projectId) {
				this.selectProject(projectId, true, true)
			}
			this.currentBill = null
			this.mode = 'stats'
		},
		onSettleClicked(projectId) {
			if (this.cospend.currentProjectId !== projectId) {
				this.selectProject(projectId, true, true)
			}
			this.currentBill = null
			this.mode = 'settle'
		},
		onTrashbinClicked(projectId) {
			if (this.cospend.currentProjectId === projectId && this.trashbinEnabled) {
				this.trashbinEnabled = false
			} else {
				this.trashbinEnabled = true
			}
			this.selectProject(projectId, true, true, false, true)
			// to show bill list instead of details view in mobile view
			this.mode = 'edition'
		},
		onCloseTrashbinClicked(projectId) {
			this.trashbinEnabled = false
			this.selectProject(projectId, true, true, false, false)
			// to show bill list instead of details view in mobile view
			this.mode = 'edition'
		},
		onClearTrashBinClicked(projectId) {
			network.clearTrashBin(projectId)
				.then(() => {
					showSuccess(t('cospend', 'Trashbin has been cleared'))
				})
			this.onCloseTrashbinClicked(projectId)
		},
		onNewMemberClicked(projectId) {
			if (this.cospend.currentProjectId !== projectId) {
				this.selectProject(projectId, true, true)
			}
			this.currentBill = null
			this.activeSidebarTab = 'project-settings'
			this.isSidebarOpen = true
			this.$nextTick(() => { this.$refs.sidebar?.focusOnAddMember() })
		},
		onNewMember(projectId, name, userid = null) {
			if (this.getMemberNames(projectId).includes(name)) {
				showError(t('cospend', 'Member {name} already exists', { name }))
			} else {
				this.createMember(projectId, name, userid)
			}
		},
		onProjectEdited(projectId, password = null) {
			this.editProject(projectId, password)
		},
		onSaveOption({ key, value }) {
			const ov = {}
			ov[key] = value
			network.saveOptionValues(ov)
		},
		getMemberNames(projectId) {
			const res = []
			for (const mid in this.members[projectId]) {
				res.push(this.members[projectId][mid].name)
			}
			return res
		},
		selectProject(projectId, save = true, pushState = false, restoreSelectedBill = false, getBills = true) {
			this.mode = 'normal'
			this.currentBill = null
			this.selectedMemberId = null
			this.selectedCategoryFilter = null
			this.selectedPaymentModeFilter = null
			this.selectedMemberFilter = null
			if (restoreSelectedBill) {
				this.getBills(projectId, this.cospend.restoredCurrentBillId, false, this.trashbinEnabled)
			} else {
				this.getBills(projectId, null, false, this.trashbinEnabled)
			}
			if (save) {
				network.saveOptionValues({ selectedProject: projectId })
			}
			this.cospend.currentProjectId = projectId
			if (pushState && !this.cospend.pageIsPublic) {
				window.history.pushState(
					null,
					null,
					generateUrl('/apps/cospend/p/{projectId}', { projectId: this.cospend.currentProjectId }),
				)
			}
		},
		deselectProject() {
			this.mode = 'normal'
			this.currentBill = null
			this.cospend.currentProjectId = null
		},
		onAutoSettled(projectId) {
			this.getBills(projectId)
		},
		onMoveBillClicked(bill) {
			if (this.isBillMovable(bill)) {
				this.showMoveModal = true
				this.billToMove = bill
			} else {
				showError(t('cospend', 'Impossible to move bill. No candidate project found.'))
			}
		},
		isBillMovable(bill) {
			// find a project with the same payer name
			const payerName = this.currentMembers[bill.payer_id].name
			let found = false
			// every() stops if lambda returns false
			Object.values(this.projects).every(p => {
				if (p.id !== this.currentProjectId) {
					if (this.projectHasMemberNamed(p.id, payerName)) {
						found = true
						return false
					}
				}
				return true
			})
			return found
		},
		projectHasMemberNamed(projectId, nameQuery) {
			const foundMember = Object.values(this.members[projectId]).find(m => {
				return m.name === nameQuery
			})
			return !!foundMember
		},
		onNewBillClicked(bill = null) {
			// if a member is selected: deselect member and get full bill list
			// then call onNewBillClicked again
			if (this.selectedMemberId
				|| this.selectedCategoryFilter !== null
				|| this.selectedPaymentModeFilter !== null) {
				this.selectedMemberId = null
				this.selectedCategoryFilter = null
				this.selectedPaymentModeFilter = null
				this.$refs.billList?.toggleFilterMode(false, false)
				this.getBills(this.cospend.currentProjectId, null)
					.then(() => { this.onNewBillClicked(bill) })
			} else {
				// find potentially existing new bill
				const billList = this.billLists[this.cospend.currentProjectId]
				const found = billList.findIndex((bill) => {
					return bill.id === 0
				})
				if (found === -1) {
					if (bill) {
						this.currentBill = {
							...bill,
							id: 0,
							// Use today's date for duplicated bills
							timestamp: nowUnix(),
						}
					} else {
						const payerId = this.defaultPayerId
						// select all owers
						const owerIds = []
						for (const mid in this.currentMembers) {
							if (this.currentMembers[mid].activated) {
								owerIds.push(this.currentMembers[mid].id)
							}
						}
						this.currentBill = {
							id: 0,
							what: '',
							timestamp: nowUnix(),
							amount: 0.0,
							payer_id: payerId,
							repeat: 'n',
							repeatuntil: null,
							repeatallactive: 0,
							repeatfreq: 1,
							owers: [],
							owerIds,
							paymentmode: 'n',
							categoryid: 0,
							paymentmodeid: 0,
							comment: '',
						}
					}
					this.billLists[this.cospend.currentProjectId].unshift(this.currentBill)
					this.currentProject.nb_bills++
				} else {
					this.currentBill = billList[found]
					if (bill) {
						Object.assign(this.currentBill, {
							...bill,
							id: 0,
							// Use today's date for duplicated bills
							timestamp: nowUnix(),
						})
					}
				}
				// select new bill in case it was not selected yet
				// this.selectedBillId = billid
				this.mode = 'edition'
				window.history.pushState(
					null,
					null,
					generateUrl('/apps/cospend/p/{projectId}/b/0', { projectId: this.cospend.currentProjectId }),
				)
			}
		},
		async onBillClicked({ projectId, billId }) {
			if (projectId !== this.cospend.currentProjectId) {
				console.debug('[cospend] click on a bill from another project')
				return
			}
			const billList = this.billLists[this.cospend.currentProjectId]
			if (billId === 0) {
				const found = billList.findIndex((bill) => { return bill.id === 0 })
				if (found !== -1) {
					this.currentBill = billList[found]
				} else {
					console.error('[cospend] click on a bill that was not found')
					return
				}
			} else {
				if (this.bills[this.cospend.currentProjectId][billId]) {
					this.currentBill = this.bills[this.cospend.currentProjectId][billId]
				} else {
					console.error('[cospend] click on a bill that was not found', billId, 'loading more bills')
					await this.getBills(projectId, billId, false, false)
				}
			}
			this.mode = 'edition'
			if (!this.cospend.pageIsPublic) {
				if (this.bills[this.cospend.currentProjectId][billId]) {
					window.history.pushState(
						null,
						null,
						generateUrl('/apps/cospend/p/{projectId}/b/{billId}', {
							projectId: this.cospend.currentProjectId,
							billId,
						}),
					)
				} else {
					this.currentBill = null
					window.history.pushState(
						null,
						null,
						generateUrl('/apps/cospend/p/{projectId}', {
							projectId: this.cospend.currentProjectId,
						}),
					)
				}
			}
		},
		onBillMoved({ newBillId, newProjectId }) {
			// close the modal
			this.showMoveModal = false
			// set the selected bill id
			this.cospend.restoredCurrentBillId = newBillId
			// select the project
			this.selectProject(newProjectId, false, true, true)
		},
		getProjects() {
			this.projectsLoading = true
			network.getLocalProjects().then((response) => {
				const responseData = response.data.ocs.data
				if (!this.cospend.pageIsPublic) {
					responseData.forEach(project => { this.addProject(project) })
					if (this.cospend.restoredCurrentProjectId !== null && this.cospend.restoredCurrentProjectId in this.projects) {
						this.selectProject(this.cospend.restoredCurrentProjectId, false, false, true)
					}
				} else {
					this.addProject(responseData)
					this.selectProject(responseData.id, false)
				}
				this.projectsLoading = false
			}).catch((error) => {
				console.debug(error)
				showError(t('cospend', 'Failed to get projects'))
			})

			if (!this.cospend.pageIsPublic) {
				this.initFederationData()
			}
		},
		initFederationData() {
			network.getFederatedProjectIds().then(response => {
				console.debug('[cospend] federated projects', response.data.ocs.data)
				response.data.ocs.data.forEach(invite => {
					const federatedProjectId = invite.remoteProjectId + '@' + invite.remoteServerUrl
					network.getProjectInfo(federatedProjectId).then(response => {
						console.debug('---------- FEDERATED PROJECT', response.data.ocs.data)
						const project = response.data.ocs.data
						this.addProject(project)
						if (this.cospend.restoredCurrentProjectId !== null && this.cospend.restoredCurrentProjectId === project.id) {
							this.selectProject(this.cospend.restoredCurrentProjectId, false, false, true)
						}
					}).catch((error) => {
						console.error(error)
						showWarning(t('cospend', 'Failed to get federated project'))
						this.unreachableFederatedProject.push(invite)
					})
				})
			})

			network.getPendingInvitations().then(response => {
				console.debug('[cospend] pending shares', response.data.ocs.data)
				this.pendingInvitations = response.data.ocs.data
			}).catch((error) => {
				console.error(error)
				showError(t('cospend', 'Failed to get pending remote invitations'))
			})
		},
		getBills(projectId, selectBillId = null, pushState = true, deleted = false) {
			this.billsLoading = true
			const catFilter = this.selectedCategoryFilter
			const pmFilter = this.selectedPaymentModeFilter
			const memberFilter = this.selectedMemberFilter
			const searchTerm = this.filterQuery
			return network.getBills(
				projectId,
				0,
				50,
				this.selectedMemberId,
				catFilter,
				pmFilter,
				selectBillId,
				searchTerm,
				deleted,
				memberFilter,
			).then((response) => {
				const responseData = response.data.ocs.data
				this.updateProjectInfo(projectId).then(() => {
					// update number of filtered bills after project info has been updated
					if (this.trashbinEnabled) {
						this.currentProject.nb_trashbin_bills = responseData.nb_bills
					} else {
						this.currentProject.nb_bills = responseData.nb_bills
					}
				})
				this.bills[projectId] = {}
				this.billLists[projectId] = responseData.bills
				responseData.bills.forEach((bill) => {
					this.bills[projectId][bill.id] = bill
				})
				if (selectBillId !== null && this.bills[projectId][selectBillId]) {
					this.currentBill = this.bills[projectId][selectBillId]
					this.mode = 'edition'
					if (pushState) {
						window.history.pushState(
							null,
							null,
							generateUrl('/apps/cospend/p/{projectId}/b/{billId}', {
								projectId: this.cospend.currentProjectId,
								billId: selectBillId,
							}),
						)
					}
				}
			}).catch((error) => {
				showError(
					t('cospend', 'Failed to get bills')
					+ ': ' + getErrorMessage(error),
				)
				console.error(error)
			}).then(() => {
				this.billsLoading = false
			})
		},
		loadMoreBills(projectId, state, deleted = false) {
			const catFilter = this.selectedCategoryFilter
			const pmFilter = this.selectedPaymentModeFilter
			const memberFilter = this.selectedMemberFilter
			const searchTerm = this.filterQuery
			network.getBills(
				projectId,
				this.billLists[projectId].length,
				20,
				this.selectedMemberId,
				catFilter,
				pmFilter,
				null,
				searchTerm,
				deleted,
				memberFilter,
			).then((response) => {
				const responseData = response.data.ocs.data
				// update number of filtered bills
				if (this.trashbinEnabled) {
					this.currentProject.nb_trashbin_bills = responseData.nb_bills
				} else {
					this.currentProject.nb_bills = responseData.nb_bills
				}
				if (!responseData.bills || responseData.bills.length === 0) {
					state.complete()
				} else {
					this.billLists[projectId] = this.billLists[projectId].concat(responseData.bills)
					responseData.bills.forEach((bill) => {
						this.bills[projectId][bill.id] = bill
					})
					state.loaded()
				}
			}).catch((error) => {
				showError(
					t('cospend', 'Failed to get bills')
					+ ': ' + getErrorMessage(error),
				)
			}).then(() => {
			})
		},
		addProject(proj) {
			this.cospend.members[proj.id] = {}
			this.members[proj.id] = this.cospend.members[proj.id]
			proj.members.forEach((member) => {
				this.cospend.members[proj.id][member.id] = member
				this.members[proj.id][member.id] = member
				this.members[proj.id][member.id].balance = proj.balance[member.id]
				this.members[proj.id][member.id].color = rgbObjToHex(member.color).replace('#', '')
			})

			this.bills[proj.id] = {}

			this.billLists[proj.id] = []

			this.cospend.projects[proj.id] = proj
			this.projects[proj.id] = proj
		},
		onProjectImported(project) {
			this.addProject(project)
			this.selectProject(project.id, true, true)
		},
		onCreateProject({ name, id, onDone }) {
			if (!name || typeof name !== 'string') {
				const error = t('cospend', 'Invalid project name')
				this.notifyActionDone(onDone, { ok: false, error }, null, error)
				return
			}
			this.createProject(name, (typeof id === 'string' && id !== '') ? id : slugify(name), onDone)
		},
		createProject(name, id, onDone = null) {
			network.createProject(name, id).then((response) => {
				this.$refs.billList?.toggleFilterMode(false, false)
				this.addProject(response.data.ocs.data)
				this.selectProject(response.data.ocs.data.id, true, true)
				this.notifyActionDone(onDone, { ok: true, projectId: response.data.ocs.data.id }, t('cospend', 'Project created'), null)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to create project') + ': ' + message,
				)
			})
		},
		removeProject(projectId) {
			this.currentBill = null
			delete this.projects[projectId]
			delete this.bills[projectId]
			delete this.billLists[projectId]
			delete this.members[projectId]
			if (this.currentProjectId === projectId) {
				this.deselectProject()
			}
		},
		deleteProject(projectId) {
			network.deleteProject(projectId).then((response) => {
				this.currentBill = null
				delete this.projects[projectId]
				delete this.bills[projectId]
				delete this.billLists[projectId]
				delete this.members[projectId]

				if (this.cospend.pageIsPublic) {
					const redirectUrl = generateUrl('/apps/cospend/login')
					window.location.replace(redirectUrl)
				}
				showSuccess(t('cospend', 'Deleted project {id}', { id: projectId }))
				if (this.currentProjectId === projectId) {
					this.deselectProject()
				}
			}).catch((error) => {
				showError(
					t('cospend', 'Failed to delete project')
					+ ': ' + getErrorMessage(error),
				)
			})
		},
		onArchiveProject({ projectId, onDone }) {
			if (!this.isKnownProject(projectId)) {
				this.notifyUnknownProject(onDone, projectId)
				return
			}
			this.archiveProject(projectId, onDone)
		},
		archiveProject(projectId, onDone = null) {
			// the server stores null for an unarchived project and a real
			// timestamp when archived; 0 means "archive now" and -1 "unarchive"
			// in the editProject request
			const willBeArchived = !!this.projects[projectId].archived_ts
			this.projects[projectId].archived_ts = willBeArchived ? constants.PROJECT_ARCHIVED_TS_UNSET : constants.PROJECT_ARCHIVED_TS_NOW
			this.editProject(projectId, null, true, onDone)
		},
		updateProjectInfo(projectId) {
			return network.getProjectInfo(projectId).then((response) => {
				const responseData = response.data.ocs.data
				this.projects[projectId].balance = responseData.balance
				let balance
				for (const memberid in responseData.balance) {
					balance = responseData.balance[memberid]
					this.members[projectId][memberid].balance = balance
				}
				// reconcile the members with the server truth (this also reverts
				// the optimistic changes of a failed member save or project edit
				// when called from their failure handlers)
				for (const member of responseData.members ?? []) {
					const stateMember = this.members[projectId]?.[member.id]
					if (!stateMember) {
						continue
					}
					stateMember.name = member.name
					stateMember.weight = member.weight
					stateMember.activated = !!member.activated
					stateMember.userid = member.userid
					stateMember.color = rgbObjToHex(member.color).replace('#', '')
				}
				this.updateProjectPrecision(projectId)

				this.projects[projectId].nb_bills = responseData.nb_bills
				this.projects[projectId].nb_trashbin_bills = responseData.nb_trashbin_bills
				this.projects[projectId].total_spent = responseData.total_spent
				this.projects[projectId].lastchanged = responseData.lastchanged
				this.projects[projectId].categories = responseData.categories
				this.projects[projectId].paymentmodes = responseData.paymentmodes
				this.projects[projectId].archived_ts = responseData.archived_ts
			}).catch((error) => {
				showError(
					t('cospend', 'Failed to update balances')
					+ ': ' + getErrorMessage(error),
				)
			})
		},
		onUpdateMaxPrecision() {
			this.updateProjectPrecision(this.currentProjectId)
		},
		updateProjectPrecision(projectId) {
			const balances = this.projects[projectId].balance
			const balanceArray = Object.values(balances)
			let precision = 1
			let sum
			do {
				precision++
				sum = balanceArray.reduce((a, b) => parseFloat(a.toFixed(precision)) + parseFloat(b.toFixed(precision)), 0)
			} while (sum !== 0.0 && precision < this.cospend.maxPrecision)
			this.projects[projectId].precision = precision
		},
		createMember(projectId, name, userid = null, onDone = null) {
			const isProjectFederated = this.projects[projectId].federated === true
			// avoid adding local users as members in federated project, the user won't exist in the remote instance
			const newMemberUserId = isProjectFederated ? null : userid
			network.createMember(projectId, name, newMemberUserId).then((response) => {
				const responseData = response.data.ocs.data
				responseData.balance = 0
				responseData.color = rgbObjToHex(responseData.color).replace('#', '')
				this.members[projectId][responseData.id] = responseData
				this.projects[projectId].members.unshift(responseData)
				// add access to this user if it's not there already
				if (responseData.userid) {
					this.addParticipantAccess(projectId, responseData.id, responseData.userid)
				}
				this.notifyActionDone(
					onDone,
					{ ok: true, projectId, memberId: responseData.id },
					t('cospend', 'Created member {name}', { name }),
					null,
				)
			}).catch((error) => {
				console.error(error)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to add member') + ': ' + message,
				)
			})
		},
		addParticipantAccess(projectId, memberid, userid) {
			const foundIndex = this.projects[projectId].shares.findIndex((access) => {
				return access.userid === userid && access.type === constants.SHARE_TYPE.USER
			})
			if (userid !== this.projects[projectId].userid && foundIndex === -1) {
				const sh = {
					user: userid,
					type: constants.SHARE_TYPE.USER,
					accesslevel: 2,
					manually_added: false,
				}
				network.createSharedAccess(projectId, sh).then((response) => {
					const newShAccess = {
						accesslevel: sh.accesslevel,
						type: sh.type,
						name: response.data.ocs.data.name,
						userid: sh.user,
						id: response.data.ocs.data.id,
						manually_added: sh.manually_added,
					}
					this.projects[projectId].shares.push(newShAccess)
				}).catch((error) => {
					showError(
						t('cospend', 'Failed to add shared access')
						+ ': ' + getErrorMessage(error),
					)
				})
			}
		},
		deleteNewBill() {
			const billList = this.billLists[this.cospend.currentProjectId]
			const newBill = billList?.find((bill) => {
				return bill.id === 0
			})
			if (newBill) {
				this.removeBillFromState(this.cospend.currentProjectId, newBill.id)
			}
		},
		onMemberEdited({ projectId, memberId }, onDone = null, successText = null) {
			this.saveMember(projectId, memberId, null, onDone, successText)
		},
		saveMember(projectId, memberId, changes = null, onDone = null, successText = null) {
			this.deleteNewBill()
			const member = this.members[projectId]?.[memberId]
			if (!member) {
				this.notifyActionDone(onDone, { ok: false, projectId, error: t('cospend', 'Unknown member') }, null, t('cospend', 'Unknown member'))
				return
			}
			// apply the changes on the state member before saving (the API response does not carry them)
			if (changes) {
				Object.assign(member, changes)
			}
			network.editMember(projectId, member).then((response) => {
				this.editMemberSuccess(projectId, memberId, response.data.ocs.data, onDone, successText)
			}).catch((error) => {
				console.error(error)
				// the optimistic member changes never reached the server: restore them from it
				this.updateProjectInfo(projectId)
				const message = getErrorMessage(error)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: message, status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to save member') + ': ' + message,
				)
			})
		},
		editMemberSuccess(projectId, memberid, member, onDone = null, successText = null) {
			if (!member) {
				// delete member
				delete this.members[projectId][memberid]
				const i = this.projects[projectId].members.findIndex((m) => m.id === memberid)
				if (i !== -1) {
					this.projects[projectId].members.splice(i, 1)
				}
				this.notifyActionDone(onDone, { ok: true, projectId, memberId: memberid }, t('cospend', 'Member deleted'), null)
			} else {
				this.updateProjectInfo(projectId)
				// add access to this user if it's not there already
				if (member.userid) {
					this.addParticipantAccess(projectId, memberid, member.userid)
				}
				this.notifyActionDone(onDone, { ok: true, projectId, memberId: memberid }, successText ?? t('cospend', 'Member saved'), null)
			}
		},
		editProject(projectId, password = null, deselectProject = false, onDone = null) {
			const project = this.projects[projectId]
			network.editProject(project, password).then((response) => {
				if (password && this.cospend.pageIsPublic) {
					this.cospend.password = password
				}
				this.updateProjectInfo(projectId).then(() => {
					this.notifyActionDone(
						onDone,
						{ ok: true, projectId, archived: !!this.projects[projectId].archived_ts },
						t('cospend', 'Project saved'),
						null,
					)
					if (deselectProject) {
						this.deselectProject()
					}
				})
			}).catch((error) => {
				console.error(error)
				// the optimistic changes never reached the server: restore them from it
				// (this re-assigns archived_ts, reverting the archive toggle)
				this.updateProjectInfo(projectId)
				this.notifyActionDone(
					onDone,
					{ ok: false, projectId, error: getErrorMessage(error), status: error.response?.status ?? null },
					null,
					t('cospend', 'Failed to edit project'),
				)
			})
		},
		onCategoryDeleted(catid) {
			let bill
			for (const bid in this.bills[this.currentProjectId]) {
				bill = this.bills[this.currentProjectId][bid]
				if (bill.categoryid === catid) {
					bill.categoryid = 0
				}
			}
		},
		onPaymentModeDeleted(pmid) {
			let bill
			for (const bid in this.bills[this.currentProjectId]) {
				bill = this.bills[this.currentProjectId][bid]
				if (bill.paymentmodeid === pmid) {
					bill.paymentmodeid = 0
				}
			}
		},
		showList() {
			this.currentBill = null
			if (this.mode === 'plugin' && this.pluginListView) {
				this.pluginListVisible = true
				return
			}
			this.mode = 'edition'
		},
	},
}
</script>

<style lang="scss" scoped>
.content-buttons {
	position: fixed !important;
	top: 56px;
	right: 14px;
}

#app-content-wrapper {
	display: flex;
}

:deep(.central-empty-content) {
	margin: 24px auto 24px auto;
}

.project-actions {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
}

.iconButton {
	padding: 0px;
}

.plugin-list-pane {
	height: 100%;
	box-sizing: border-box;
	/* the navigation toggle button floats over the top-left corner of the list
	   pane: reserve that zone so plugin content is never placed under it */
	padding-top: calc(var(--app-navigation-padding) + var(--default-clickable-area));
}
</style>

<style>
	#content * {
		box-sizing: border-box;
	}
</style>
