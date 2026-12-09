<div>
	<div class="field type-filter">
		<label class="label"><?= __( 'Type', 'wkr' ) ?></label>
		<div class="buttons">
			<button type="button" class="button is-small" :class="typeClass( '' )"
				@click="update( { type: '' } )"><?= __( 'All', 'wkr' ) ?></button>
			<button v-for="type in types" :key="type" type="button"
				class="button is-small" :class="typeClass( type )"
				@click="update( { type: type } )">{{ type }}</button>
		</div>
	</div>
	<div class="filter-bar">
		<div class="field">
			<label class="label"><?= __( 'Order', 'wkr' ) ?></label>
			<div class="select is-small"><select :value="orderValue" @change="setOrder( $event.target.value )">
				<option value="post_date:DESC"><?= __( 'Newest', 'wkr' ) ?></option>
				<option value="post_date:ASC"><?= __( 'Oldest', 'wkr' ) ?></option>
				<option value="post_title:ASC"><?= __( 'Title A–Z', 'wkr' ) ?></option>
			</select></div>
		</div>
		<div class="field is-flex-grow-1">
			<label class="label"><?= __( 'Search', 'wkr' ) ?></label>
			<div class="field has-addons">
				<div class="control is-expanded">
					<div v-if="filters.search" class="input is-small is-flex is-align-items-center">
						<span class="tag is-info is-light">
							{{ filters.search }}
							<button class="delete is-small" type="button" aria-label="<?= esc_attr__( 'Clear', 'wkr' ) ?>"
								@click="clearSearch"></button>
						</span>
					</div>
					<input v-else class="input is-small" type="search" v-model="searchDraft"
						placeholder="<?= esc_attr__( 'Title keyword, press Enter to search', 'wkr' ) ?>" @keydown.enter.prevent="update( { search: searchDraft } )">
				</div>
			</div>
		</div>
	</div>
	<div v-if="loading" class="notice"><?= __( 'Loading…', 'wkr' ) ?></div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="table-wrap">
			<table class="table is-fullwidth is-hoverable">
				<thead>
					<tr>
						<th>ID</th>
						<th><?= __( 'Title', 'wkr' ) ?></th>
						<th><?= __( 'Type', 'wkr' ) ?></th>
						<th><?= __( 'Status', 'wkr' ) ?></th>
						<th><?= __( 'Terms', 'wkr' ) ?></th>
						<th><?= __( 'Date', 'wkr' ) ?></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="item in items" :key="item.ID">
						<td>{{ item.ID }}</td>
						<td>{{ item.post_title }}</td>
						<td>{{ item.post_type }}</td>
						<td><span class="tag is-light">{{ item.post_status }}</span></td>
						<td>{{ termText( item ) }}</td>
						<td>{{ formatDate( item.post_date ) }}</td>
					</tr>
				</tbody>
			</table>
		</div>
		<div v-if="loaded && items.length === 0" class="notice"><?= __( 'No posts found', 'wkr' ) ?></div>
		<div class="pager">
			<button class="button is-small" type="button" :disabled="page <= 1" @click="prev"><?= __( 'Previous', 'wkr' ) ?></button>
			<span><?= str_replace( '{n}', '{{ page }}', __( 'Page {n}', 'wkr' ) ) ?></span>
			<button class="button is-small" type="button" :disabled="!hasMore" @click="next"><?= __( 'Next', 'wkr' ) ?></button>
		</div>
	</template>
</div>
