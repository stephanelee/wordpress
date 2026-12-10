<?php
defined( 'ABSPATH' ) || exit;

// Reviewed Orchard Object Cache loaders, including the legacy loader retained on upgrades, and the runtime they delegate to.
// Returned rather than declared, so a copy of this plugin in another folder can load it without redeclaring anything.
return array(
	'loaders' => array(
		'f9d17b5449f730b427f0d65d685d94812d12e573a16707042d4b1b4341b1cc33',
		'a62734cab76329474d53b303f429ed5da8bca31d4b2116bd77dabe77b1de6733',
	),
	'runtime' => array(
		'api.php' => '583cc61c8bd550e012747df670df2af1e8e562c828fb5a5620019c006f611ad9',
		'bootstrap.php' => '306b83300c80df818307e0f7fc7a0787cffcea295d1a57989826a459f257c693',
		'cache.php' => '5cceeeb92e166367ccfbf2c15e9a397c2f103de20c3a40be6c7db2d7f60999bd',
		'storage.php' => 'e6474df29aa590b173406752dd7e7a900dd2ba070042739c386ac47bbfdffe11',
		'connection.php' => 'dc0cf1eac8557d8026dc2e6905ffc10b2c168c25e96ec4106fbadcae8e515fbf',
	),
);
