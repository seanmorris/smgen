<footer class="footer">
	<div class = "page-rule row">
		<?php if(menuRegionExists('footer')): ?><nav class="footer-menus"><?php renderMenuRegion('footer', ['showLabel' => true]); ?></nav><?php endif; ?>
		<div class = "col">
			<span>&copy; <?=date('Y');?> <?=escapeTemplate(getConf('ORGANIZATION') ?: 'Organization Name');?></span>
			<a href="<?=escapeTemplate(resolveAssetUrl('/sitemap.xml'))?>" target="_blank" rel="noopener noreferrer">
				<img src="<?=escapeTemplate(resolveAssetUrl('/sitemap-badge.png'))?>" width="80" height="15" alt="XML sitemap">
			</a>
		</div>
	</div>
</footer>
