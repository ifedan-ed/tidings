<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<div id="tidings-admin" class="section">
	<h2><?php p($l->t('Tidings')); ?></h2>
	<form class="tidings-admin__form">
		<p>
			<label for="tidings-jmap-url"><?php p($l->t('Mail server URL')); ?></label><br>
			<input id="tidings-jmap-url" name="jmapUrl" type="url" required placeholder="https://mail.example.com" value="<?php p($_['jmapUrl']); ?>" style="width: 28em">
		</p>
		<p>
			<label for="tidings-oauth-client"><?php p($l->t('OAuth client ID')); ?></label><br>
			<input id="tidings-oauth-client" name="oauthClientId" type="text" value="<?php p($_['oauthClientId']); ?>" style="width: 28em">
		</p>
		<p>
			<label for="tidings-indexer-url"><?php p($l->t('Indexer URL')); ?></label><br>
			<input id="tidings-indexer-url" name="indexerUrl" type="url" placeholder="http://tidings-indexer:8080" value="<?php p($_['indexerUrl']); ?>" style="width: 28em">
		</p>
		<p>
			<label for="tidings-indexer-secret"><?php p($l->t('Indexer secret')); ?></label><br>
			<input id="tidings-indexer-secret" name="indexerSecret" type="password" autocomplete="new-password" placeholder="<?php p($_['hasSecret'] ? $l->t('Saved') : ''); ?>" style="width: 28em">
		</p>
		<p>
			<label for="tidings-link-threshold"><?php p($l->t('Send as link above (MB)')); ?></label><br>
			<input id="tidings-link-threshold" name="linkThresholdMb" type="number" min="1" max="10240" value="<?php p((string)$_['linkThresholdMb']); ?>">
		</p>
		<p>
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<span class="tidings-admin__status" role="status"></span>
		</p>
	</form>
</div>
