<?php // phpcs:ignoreFile WordPress.Files.FileName
/**
 * Settings Page Configuration
 *
 * This file is OPTIONAL. If not present, defaults are used.
 */

return array(
	// Page configuration.
	'menu_title'     => __( 'Settings', 'campaignbridge' ),
	'page_title'     => __( 'Settings', 'campaignbridge' ),
	'description'    => __( 'Configure your email defaults, brand, provider connections, and delivery policies.', 'campaignbridge' ),
	'capability'     => \CampaignBridge\Core\Capabilities::MANAGE,
	'position'       => 10,
	'product_header' => true,
	'assets'         => array(
		'asset_styles' => array(
			'campaignbridge-settings' => 'dist/styles/admin/screens/settings.asset.php',
		),
	),
	'tabs'           => array(
		'general'   => array(
			'label' => __( 'General', 'campaignbridge' ),
			'order' => 10,
		),
		'brand'     => array(
			'label' => __( 'Brand', 'campaignbridge' ),
			'order' => 20,
		),
		'providers' => array(
			'label'      => __( 'Providers', 'campaignbridge' ),
			'order'      => 30,
			'capability' => \CampaignBridge\Core\Capabilities::MANAGE_CONNECTIONS,
		),
		'policies'  => array(
			'label'      => __( 'Policies', 'campaignbridge' ),
			'order'      => 40,
			'capability' => \CampaignBridge\Core\Capabilities::MANAGE,
		),
	),
);
