<?php

use Smgen\Template\PageContext;

/** Render the reusable default site footer for one page. */
return static function(PageContext $page): void {
	?>
<footer class="footer">
	<div class = "page-rule row">
		<?php if($page->menuRegionExists('footer')): ?><nav class="footer-menus" aria-label="Footer"><?=$page->renderMenuRegion('footer', ['showLabel' => true])?></nav><?php endif; ?>
		<div class = "col">
			<span>&copy; <?=date('Y')?> <?=$page->escape($page->config('ORGANIZATION') ?: 'Organization Name')?></span>
			<a href="<?=$page->escape($page->assetUrl('/sitemap.xml'))?>">Sitemap</a>
		</div>
	</div>
</footer>
	<?php
};
