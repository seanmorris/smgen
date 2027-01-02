<section class = "heading">
	<div class = "page-rule">
		<header>
			<div class = "row wide">
				<nav>
					<a class = "logo" href = "<?=escapeTemplate(resolveAssetUrl('/'))?>">
						<?php if(staticAssetExists('/logo.svg')): ?>
						<img src="<?=escapeTemplate(resolveAssetUrl('/logo.svg'))?>" class="logo-image" alt="" width="216" height="210">
						<?php endif; ?>
						<span class = "col">
							<span class = "logo-text">
								<?=escapeTemplate(getConf('PRODUCT_NAME') ?: 'Product Name');?>
							</span>
							<?php if(getConf('TAGLINE')): ?>
							<span class = "tagline-text"><?=escapeTemplate(getConf('TAGLINE') ?: 'Tagline');?></span>
							<?php endif; ?>
						</span>
					</a>
				</nav>
				<div class = "header-fill">
					<?php if((string) getConf('SEARCH_ENABLED') === '1'): ?>
					<div class = "search-wrapper">
						<input id="search-query" type="search" placeholder="search" aria-label="Search" aria-controls="search-results" autocomplete="off" data-search-index="<?=escapeTemplate(resolveAssetUrl('/search.bin'))?>" data-search-reader="<?=escapeTemplate(resolveAssetUrl(getConf('SEARCH_READER')))?>" data-search-results="#search-results" />
						<ul class="search-menu" id="search-results" aria-live="polite"></ul>
					</div>
					<?php endif; ?>
					<div class = "links">
						<a class = "github-icon" title = "github" href = "https://github.com/seanmorris/smgen" target="_blank" rel="noopener noreferrer"></a>
						<button type="button" data-toggle-theme-variant aria-label="Toggle color theme"></button>
					</div>
				</div>
			</div>
		</header>
	</div>
	<?php if($heroHtml??false): ?>
	<div class = "page-rule">
		<?=$heroHtml;?>
	</div>
	<?php endif; ?>
</section>
