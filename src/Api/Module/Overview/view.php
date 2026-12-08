<div>
	<div v-if="loading" class="notice"><?= __( 'Loading…', 'wkr' ) ?></div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="columns is-multiline">
			<div class="column is-12">
				<div class="box">
					<p class="heading"><i class="fa-solid fa-server" aria-hidden="true"></i> <?= __( 'Site', 'wkr' ) ?></p>
					<div class="site-grid">
						<div><span class="has-text-grey"><?= __( 'Host', 'wkr' ) ?></span><p>{{ site.host || '-' }}</p></div>
						<div><span class="has-text-grey"><?= __( 'Theme', 'wkr' ) ?></span><p>{{ site.theme || '-' }}</p></div>
						<div><span class="has-text-grey">PHP</span><p>{{ site.php || '-' }}</p></div>
					</div>
				</div>
			</div>
			<div class="column is-6">
				<div class="box">
					<p class="heading"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i> <?= __( 'Health', 'wkr' ) ?> <span class="tag" :class="statusClass">{{ health.status }}</span></p>
					<table class="table is-fullwidth">
						<tbody>
							<tr><th><?= __( 'Database', 'wkr' ) ?></th><td :class="statusClassOf( health.checks.db )">{{ health.checks.db }}</td></tr>
							<tr><th><?= __( 'Cache', 'wkr' ) ?></th><td :class="statusClassOf( health.checks.redis )">{{ health.checks.redis }}</td></tr>
							<tr><th><?= __( 'Status', 'wkr' ) ?></th><td :class="statusClassOf( health.status )">{{ health.status }}</td></tr>
							<tr><th><?= __( 'Requests', 'wkr' ) ?></th><td>{{ health.requests }}</td></tr>
						</tbody>
					</table>
				</div>
			</div>
			<div class="column is-6">
				<div class="box">
					<p class="heading"><i class="fa-solid fa-users" aria-hidden="true"></i> <?= __( 'Recent users', 'wkr' ) ?></p>
					<table v-if="users.length" class="table is-fullwidth">
						<thead>
							<tr>
								<th><?= __( 'User', 'wkr' ) ?></th>
								<th><?= __( 'Email', 'wkr' ) ?></th>
								<th><?= __( 'Registered', 'wkr' ) ?></th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="user in users" :key="user.ID">
								<td>{{ user.display_name }}</td>
								<td>{{ user.user_email }}</td>
								<td>{{ formatDate( user.user_registered ) }}</td>
							</tr>
						</tbody>
					</table>
					<p v-else class="has-text-grey"><?= __( 'No users yet', 'wkr' ) ?></p>
				</div>
			</div>
		</div>
	</template>
</div>
