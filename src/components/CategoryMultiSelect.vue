<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelect
		:model-value="selectedCategoryItem"
		class="categoryMultiSelect"
		:input-label="inputLabel"
		:aria-label-combobox="inputLabel ? undefined : t('cospend', 'Category selector')"
		label="displayName"
		:disabled="disabled"
		:clearable="false"
		:placeholder="placeholder"
		:options="formattedOptions"
		@update:model-value="onCategorySelected" />
</template>

<script>
import NcSelect from '@nextcloud/vue/components/NcSelect'

export default {
	name: 'CategoryMultiSelect',

	components: {
		NcSelect,
	},

	props: {
		disabled: {
			type: Boolean,
			default: false,
		},
		inputLabel: {
			type: String,
			default: null,
		},
		placeholder: {
			type: String,
			required: true,
		},
		categories: {
			type: Array,
			required: true,
		},
		value: {
			type: Object,
			default: () => null,
		},
	},

	emits: ['input'],

	data() {
		return {}
	},

	computed: {
		formattedOptions() {
			return this.categories.map(c => {
				return {
					...c,
					displayName: c.icon + ' ' + c.name,
				}
			})
		},
		selectedCategoryItem() {
			return this.value
				? {
						...this.value,
						displayName: this.value.icon + ' ' + this.value.name,
					}
				: null
		},
	},

	methods: {
		onCategorySelected(selected) {
			this.$emit('input', selected)
		},
	},
}
</script>

<style scoped lang="scss">
/*
.categoryMultiSelect {
	height: 48px;
}
*/
</style>
