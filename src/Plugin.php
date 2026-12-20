<?php
/**
 * Main plugin bootstrap.
 *
 * @package VacuumImageOptimizer
 */

namespace VacuumImageOptimizer;

use VacuumImageOptimizer\Admin\Assets;
use VacuumImageOptimizer\Admin\DeliveryMigrationAjax;
use VacuumImageOptimizer\Admin\Menu;
use VacuumImageOptimizer\Admin\Onboarding;
use VacuumImageOptimizer\Admin\ReportExporter;
use VacuumImageOptimizer\Backup\BackupCleanup;
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;
use VacuumImageOptimizer\Core\Installer;
use VacuumImageOptimizer\Media\AttachmentActions;
use VacuumImageOptimizer\Media\LibraryIntegration;
use VacuumImageOptimizer\Queue\AjaxController;
use VacuumImageOptimizer\Settings\CompressionSettings;
use VacuumImageOptimizer\Frontend\DeliveryEngine;
use VacuumImageOptimizer\Frontend\LazyLoad;
use VacuumImageOptimizer\Upload\UploadAutomation;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the plugin foundation.
 */
class Plugin {

	/**
	 * Single plugin instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Admin menu service.
	 *
	 * @var Menu|null
	 */
	private ?Menu $menu = null;

	/**
	 * Admin asset service.
	 *
	 * @var Assets|null
	 */
	private ?Assets $assets = null;

	/**
	 * Media Library integration service.
	 *
	 * @var LibraryIntegration|null
	 */
	private ?LibraryIntegration $media_library = null;

	/**
	 * Attachment action service.
	 *
	 * @var AttachmentActions|null
	 */
	private ?AttachmentActions $attachment_actions = null;

	/**
	 * Backup infrastructure service.
	 *
	 * @var BackupManager|null
	 */
	private ?BackupManager $backup_manager = null;

	/**
	 * Compression settings service.
	 *
	 * @var CompressionSettings|null
	 */
	private ?CompressionSettings $compression_settings = null;

	/**
	 * Queue AJAX controller.
	 *
	 * @var AjaxController|null
	 */
	private ?AjaxController $queue_ajax = null;

	/** Existing-media delivery migration endpoints. */
	private ?DeliveryMigrationAjax $delivery_migration_ajax = null;

	/**
	 * Report CSV exporter.
	 *
	 * @var ReportExporter|null
	 */
	private ?ReportExporter $report_exporter = null;

	/**
	 * Setup wizard service.
	 *
	 * @var Onboarding|null
	 */
	private ?Onboarding $onboarding = null;

	/**
	 * Upload automation service.
	 *
	 * @var UploadAutomation|null
	 */
	private ?UploadAutomation $upload_automation = null;

	/**
	 * Frontend delivery service.
	 *
	 * @var DeliveryEngine|null
	 */
	private ?DeliveryEngine $delivery_engine = null;

	/**
	 * Frontend lazy loading service.
	 *
	 * @var LazyLoad|null
	 */
	private ?LazyLoad $lazy_load = null;

	/**
	 * Backup cleanup cron service.
	 *
	 * @var BackupCleanup|null
	 */
	private ?BackupCleanup $backup_cleanup = null;

	/**
	 * Create the plugin instance.
	 */
	private function __construct() {
		$this->load_textdomain();

		if ( is_admin() ) {
			$this->register_admin_hooks();
		} else {
			$this->delivery_engine = new DeliveryEngine();
			// Register before send_headers so cache negotiation is visible to page/CDN layers.
			add_action( 'init', [ $this->delivery_engine, 'register' ] );

			$this->lazy_load = new LazyLoad();
			add_action( 'wp', [ $this->lazy_load, 'register' ] );
		}

		$this->upload_automation = new UploadAutomation();
		$this->upload_automation->register();

		// Cron runs outside the admin context, so register the handler everywhere.
		$this->backup_cleanup = new BackupCleanup();
		$this->backup_cleanup->register();
		add_action( 'delete_attachment', [ $this, 'cleanup_deleted_attachment' ], 10, 1 );
	}

	/**
	 * Remove plugin-owned derivatives before WordPress deletes the source file.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function cleanup_deleted_attachment( int $attachment_id ): void {
		( new \VacuumImageOptimizer\Engine\RestoreEngine() )->cleanup_deleted_attachment( $attachment_id );
	}

	/**
	 * Get the single plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register the plugin locale override.
	 *
	 * @return void
	 */
	private function load_textdomain(): void {
		// WordPress loads plugin translations on demand; this keeps the interface-language override available before that happens.
		add_filter( 'plugin_locale', [ $this, 'filter_plugin_locale' ], 10, 2 );
	}

	/**
	 * Override the locale for this plugin's text domain when a language is selected.
	 *
	 * Resolution order: plugin override language, then the WordPress site locale.
	 *
	 * @param string $locale Current locale.
	 * @param string $domain Text domain being loaded.
	 * @return string
	 */
	public function filter_plugin_locale( $locale, $domain ) {
		if ( 'vacuum-image-optimizer' !== $domain ) {
			return $locale;
		}

		if ( ! CompressionSettings::is_language_overridden() ) {
			return $locale;
		}

		return CompressionSettings::get_interface_language();
	}

	/**
	 * Run a bounded legacy-backup batch only on the plugin administration screen.
	 *
	 * @return void
	 */
	public function maybe_migrate_legacy_backups(): void {
		$page                = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$method              = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$migration_requested = isset( $_GET['vacimg_migrate_backups'] ) && '1' === sanitize_key( wp_unslash( $_GET['vacimg_migrate_backups'] ) );

		if ( ! $migration_requested || 'GET' !== $method || wp_doing_ajax() || 'vacuum-image-optimizer' !== $page || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'vacimg_migrate_backups' );
		( new BackupMigrator( $this->backup_manager ) )->run_batch();
	}

	/**
	 * Register admin-only hooks.
	 *
	 * @return void
	 */
	private function register_admin_hooks(): void {
		$this->menu                 = new Menu();
		$this->assets               = new Assets();
		$this->media_library        = new LibraryIntegration();
		$this->attachment_actions   = new AttachmentActions();
		$this->backup_manager       = new BackupManager();
		$this->compression_settings = new CompressionSettings();
		$this->queue_ajax           = new AjaxController();
		$this->queue_ajax->register();
		$this->delivery_migration_ajax = new DeliveryMigrationAjax();
		$this->delivery_migration_ajax->register();
		$this->report_exporter      = new ReportExporter();
		$this->report_exporter->register();
		$this->onboarding           = new Onboarding();
		$this->onboarding->register();

		add_action( 'admin_menu', [ $this->menu, 'register' ] );
		add_action( 'admin_enqueue_scripts', [ $this->assets, 'enqueue' ] );
		add_action( 'admin_init', [ Installer::class, 'maybe_upgrade' ] );
		add_action( 'admin_init', [ $this->compression_settings, 'register' ] );
		add_action( 'admin_init', array( $this, 'maybe_migrate_legacy_backups' ), 20 );
		add_action( 'admin_init', [ $this->media_library, 'register' ] );
		add_action( 'admin_init', [ $this->attachment_actions, 'register' ] );
	}
}
