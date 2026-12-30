<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div class="tableWrapper"
			@mouseleave="selectedMemberDataset = null ; hoveredTableMonth = null">
			<VTable
				class="memberMonthlyTable coloredTable"
				:class="{ withTotal: monthColumns.length > 0 }"
				:data="memberMonthlyStats">
				<template #head>
					<VTh sort-key="member.name">
						{{ t('cospend', 'Member/Month') }}
					</VTh>
					<VTh v-for="(month, index) in monthColumns"
						:key="month"
						:sort-key="month"
						:class="{ selected: selectedMemberMonthlyCol === index }">
						{{ month }}{{ currencySuffix }}
					</VTh>
					<VTh v-if="monthColumns.length"
						sort-key="total">
						{{ t('cospend', 'Total') }}{{ currencySuffix }}
					</VTh>
					<VTh v-if="hasAverage"
						:sort-key="averageKey">
						{{ averageKey }}{{ currencySuffix }}
					</VTh>
				</template>
				<template #body="{ rows }">
					<tr v-for="row in rows"
						:key="row.member.id"
						:class="{ 'all-members': row.member.id === 0 }"
						@mouseenter="selectedMemberDataset = row.member.id">
						<td :style="'border-left: 4px solid ' + mySanitizeColor(myGetMemberColor(row.member.id)) + ';' + myGetRowTintStyle(row.member.id)">
							<div class="left-aligned-cell-content">
								<MemberAvatar v-if="row.member.id !== 0"
									:member="members[row.member.id]"
									:size="24" />
								<span>
									{{ (row.member.id !== 0) ? myGetSmartMemberName(row.member.id) : row.member.name }}
								</span>
							</div>
						</td>
						<td v-for="(month, index) in monthColumns"
							:key="month"
							:class="{ selected: selectedMemberMonthlyCol === index }"
							:style="myGetRowTintStyle(row.member.id)"
							@mouseenter="hoveredTableMonth = month">
							{{ (row[month] || 0).toFixed(2) }}
						</td>
						<td v-if="monthColumns.length"
							:style="myGetRowTintStyle(row.member.id)">
							{{ (row.total || 0).toFixed(2) }}
						</td>
						<td v-if="hasAverage"
							:style="myGetRowTintStyle(row.member.id)">
							{{ (row[averageKey] || 0).toFixed(2) }}
						</td>
					</tr>
				</template>
			</VTable>
		</div>
		<div class="memberMonthlyChart"
			@mouseleave="selectedMemberMonthlyCol = null">
			<LineChartJs v-if="stats"
				:chart-data="chartDataWithSelection"
				:chart-options="memberMonthlyChartOptions" />
			<div v-else-if="loadingStats" class="loading loading-stats-animation" />
		</div>
	</div>
</template>

<script>
import MemberAvatar from '../avatar/MemberAvatar.vue'

import { getSmartMemberName, sanitizeColor } from '../../utils.js'
import LineChartJs from '../chart.js/LineChartJs.vue'
import { VTable, VTh } from '../../smart-table-components.js'

export default {
	name: 'MemberMonthly',

	components: {
		MemberAvatar,
		LineChartJs,
		VTable,
		VTh,
	},

	props: {
		projectId: {
			type: String,
			required: true,
		},
		stats: {
			type: Object,
			required: true,
		},
		memberIds: {
			type: Array,
			required: true,
		},
		realMonths: {
			type: Array,
			required: true,
		},
		chartTitle: {
			type: String,
			required: true,
		},
		baseLineChartOptions: {
			type: Object,
			required: true,
		},
		currencyName: {
			type: String,
			default: '',
		},
	},

	data() {
		return {
			cospend: OCA.Cospend.state,
			loadingStats: false,
			selectedMemberMonthlyCol: null,
			selectedMemberDataset: null,
			hoveredTableMonth: null,
		}
	},

	computed: {
		members() {
			return this.cospend.members[this.projectId]
		},
		averageKey() {
			return t('cospend', 'Average per month')
		},
		hasAverage() {
			return this.averageKey in this.stats
		},
		currencySuffix() {
			return this.currencyName ? ' (' + this.currencyName + ')' : ''
		},
		monthColumns() {
			return this.realMonths.filter((month) => month in this.stats)
		},
		memberMonthlyStats() {
			const memberIds = this.memberIds
			const mids = memberIds.slice()
			mids.push('0')
			return mids.map((mid) => {
				const row = {
					member: mid === '0' ? { name: t('cospend', 'All members'), id: 0 } : this.cospend.members[this.projectId][mid],
				}
				for (const month in this.stats) {
					row[month] = this.stats[month][mid] || 0
				}
				row.total = this.monthColumns.reduce((acc, month) => acc + row[month], 0)
				return row
			})
		},
		chartData() {
			const memberDatasets = []
			let member
			const memberDict = {
				...this.members,
				0: {
					name: t('cospend', 'All members'),
					color: this.myGetMemberColor(0),
				},
			}
			for (const mid in memberDict) {
				member = memberDict[mid]
				const paid = []
				for (const month of this.realMonths) {
					if (mid in this.stats[month]) {
						paid.push(this.stats[month][mid].toFixed(2))
					}
				}
				// check if data is complete (would be better to be sure of member list, like get it from the stats request)
				if (paid.length !== this.realMonths.length) {
					continue
				}

				const dataset = {
					id: parseInt(mid),
					label: member.name,
					// FIXME hacky way to change alpha channel:
					backgroundColor: '#' + member.color + '4D',
					pointBackgroundColor: '#' + member.color,
					borderColor: '#' + member.color,
					pointHighlightStroke: '#' + member.color,
					// lineTension: 0.2,
					data: paid,
					hidden: parseInt(mid) === 0,
					pointRadius: Array(this.realMonths.length).fill(0),
					fill: false,
					order: 0,
					borderWidth: 3,
				}
				memberDatasets.push(dataset)
			}
			return {
				labels: this.realMonths,
				datasets: memberDatasets,
			}
		},
		chartDataWithSelection() {
			if (this.selectedMemberDataset) {
				// row index
				const selectedDatasetIndex = this.chartData.datasets.findIndex((ds) => {
					return ds.id === this.selectedMemberDataset
				})
				// column index
				const hoveredTableMonthIndex = this.chartData.labels.indexOf(this.hoveredTableMonth)
				const selectedDatasetPointRadius = Array(this.chartData.labels.length).fill(0)
				selectedDatasetPointRadius[hoveredTableMonthIndex] = 10

				return {
					labels: this.chartData.labels,
					datasets: [
						...this.chartData.datasets.slice(0, selectedDatasetIndex),
						{
							...this.chartData.datasets[selectedDatasetIndex],
							pointRadius: selectedDatasetPointRadius,
							order: -1,
							borderWidth: 5,
							fill: 'origin',
						},
						...this.chartData.datasets.slice(selectedDatasetIndex + 1, this.chartData.datasets.length),
					],
				}
			} else {
				return {
					labels: this.chartData.labels,
					datasets: this.chartData.datasets,
				}
			}
		},
		memberMonthlyChartOptions() {
			return {
				...this.baseLineChartOptions,
				plugins: {
					...this.baseLineChartOptions.plugins,
					title: {
						display: true,
						text: this.chartTitle,
					},
				},
				onHover: this.onMemberMonthlyChartHover,
			}
		},
	},

	watch: {
	},

	mounted() {
	},

	methods: {
		onMemberMonthlyChartHover(event, data) {
			if (data.length > 0 && data[0].index !== undefined) {
				this.selectedMemberMonthlyCol = data[0].index
			}
		},
		myGetSmartMemberName(mid) {
			let smartName = getSmartMemberName(this.projectId, mid)
			if (smartName === t('cospend', 'You')) {
				smartName += ' (' + this.members[mid].name + ')'
			}
			return smartName
		},
		myGetMemberColor(mid) {
			if (mid === 0) {
				return '999999'
			} else {
				return this.members[mid].color
			}
		},
		myGetRowTintStyle(mid) {
			const tint = this.mySanitizeColor(this.myGetMemberColor(mid)) + '26'
			return 'background-image: linear-gradient(' + tint + ', ' + tint + ');'
		},
		mySanitizeColor(color) {
			return sanitizeColor(color)
		},
	},
}
</script>

<style scoped lang="scss">
.memberMonthlyTable {
	overflow: scroll;
	max-height: 500px;
	th {
		position: sticky;
		top: 0;
		z-index: 9;
		background-color: var(--color-main-background);
		border-radius: 0;
	}
	td {
		border-bottom: 1px solid var(--color-border);
		border-right: 1px solid var(--color-border);
		border-radius: 0;
		padding: 6px;
	}
	th:first-child,
	td:first-child {
		position: sticky;
		left: 0;
		z-index: 10;
		background-color: var(--color-main-background);
		box-shadow: 2px 0 4px -2px rgba(0, 0, 0, 0.15);
	}
	&.withTotal {
		th:last-child,
		td:last-child,
		th:nth-last-child(2),
		td:nth-last-child(2) {
			position: sticky;
			z-index: 10;
			background-color: var(--color-main-background);
		}
		th:last-child,
		td:last-child {
			right: 0;
			width: 8em;
			min-width: 8em;
			max-width: 8em;
		}
		th:nth-last-child(2),
		td:nth-last-child(2) {
			right: 8em;
			box-shadow: -2px 0 4px -2px rgba(0, 0, 0, 0.15);
		}
	}

	th.selected,
	td.selected {
		background-color: var(--color-primary-light);
		font-weight: bold;
	}
	td:first-child {
		padding: 6px 5px;
	}
}

table td span {
	vertical-align: middle;
}

.memberMonthlyChart {
	height: 400px;
}
</style>
