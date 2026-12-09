<?php
declare( strict_types=1 );

/**
 * 权限查看视图：展示当前登录用户与能力，数据来自会话接口。
 *
 * @var array<string, mixed> $view 模块初始化数据，本模块不使用
 */
?>
<div>
	<div v-if="loading" class="notice"><?= __( 'Loading…', 'wkr' ) ?></div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="box">
			<p class="heading"><i class="fa-solid fa-user" aria-hidden="true"></i> <?= __( 'Current user', 'wkr' ) ?></p>
			<table class="table is-fullwidth">
				<tbody>
					<tr><th><?= __( 'Logged in', 'wkr' ) ?></th><td>{{ session.logged_in }}</td></tr>
					<tr><th><?= __( 'User ID', 'wkr' ) ?></th><td>{{ session.user ? session.user.id : '-' }}</td></tr>
					<tr><th><?= __( 'Roles', 'wkr' ) ?></th><td>{{ roleText }}</td></tr>
				</tbody>
			</table>
		</div>
		<div class="box">
			<p class="heading"><i class="fa-solid fa-key" aria-hidden="true"></i> <?= __( 'Capabilities', 'wkr' ) ?></p>
			<div class="tags">
				<span class="tag is-info" v-for="capability in session.capabilities" :key="capability">{{ capability }}</span>
			</div>
			<p v-if="!session.capabilities.length" class="has-text-grey"><?= __( 'No capabilities', 'wkr' ) ?></p>
		</div>
		<button class="button is-small" type="button" @click="loadSession"><?= __( 'Refresh', 'wkr' ) ?></button>
	</template>
</div>
