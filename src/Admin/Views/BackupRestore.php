<?php
/**
 * Backup & Restore tab view.
 *
 * @package VacuumImageOptimizer\Admin\Views
 */

namespace VacuumImageOptimizer\Admin\Views;

use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;
use VacuumImageOptimizer\Backup\BackupPathHelper;
use VacuumImageOptimizer\Settings\CompressionSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backup & Restore settings view.
 */
class BackupRestore {

	/**
	 * Render the backup & restore content.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'vacuum-image-optimizer' ) );
		}

		$path_helper = new BackupPathHelper();
		$path_helper->remember_document_root_context();
		$backup_manager = new BackupManager( $path_helper );
		$backup_path    = $backup_manager->get_backup_directory();
		$storage_ready  = $backup_manager->is_backup_directory_writable();
		$legacy_backups = ( new BackupMigrator( $backup_manager ) )->count_legacy_backups();
		$settings       = CompressionSettings::get();
		$backups_on     = ! empty( $settings['enable_backups'] );
		?>
		<div class="vacimg-backup">
			<div class="vacimg-card">
				<h2><?php esc_html_e( 'Backup & Restore', 'vacuum-image-optimizer' ); ?></h2>

				<?php settings_errors( CompressionSettings::OPTION_NAME ); ?>

				<?php if ( $backups_on && ! $storage_ready ) : ?>
					<div class="notice notice-error inline">
						<p><?php echo esc_html( $backup_manager->get_storage_diagnostic() ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( $legacy_backups > 0 ) : ?>
					<div class="notice notice-warning inline">
						<p>
							<?php /* translators: %1$d: Number of legacy backup files. */ ?>
							<?php echo esc_html( sprintf( __( '%1$d legacy backup(s) remain in the uploads directory. These files may be publicly accessible. Migrate them to private storage in batches and continue until the count reaches zero.', 'vacuum-image-optimizer' ), $legacy_backups ) ); ?>
							<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'vacimg_migrate_backups', '1', admin_url( 'upload.php?page=vacuum-image-optimizer&tab=backup-restore' ) ), 'vacimg_migrate_backups' ) ); ?>"><?php esc_html_e( 'Migrate next batch', 'vacuum-image-optimizer' ); ?></a>
						</p>
					</div>
				<?php endif; ?>

				<?php $migration_result = get_option( 'vacimg_backup_migration_last_run', array() ); ?>
                <div class="notice notice-warning inline">
                    <p><?php esc_html_e( 'Legacy backup URLs may remain cached after migration. Removing the origin file does not invalidate every cache. Ask your host to block legacy backup URLs and invalidate the affected proxy or CDN entries, then verify anonymous requests cannot retrieve them.', 'vacuum-image-optimizer' ); ?></p>
                    <p><?php esc_html_e( 'Origin protection has not been verified by this plugin. External cache status is unknown, even when migration is complete.', 'vacuum-image-optimizer' ); ?></p>
                </div>

				<?php if ( $legacy_backups > 0 && is_array( $migration_result ) && ! empty( $migration_result['failed'] ) ) : ?>
					<div class="notice notice-error inline">
						<p><?php esc_html_e( 'Some backups could not be migrated and were preserved. Check private storage permissions and the backup records before retrying. Ask your host to block public access to the legacy uploads backup directory while these files remain there.', 'vacuum-image-optimizer' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! $backups_on ) : ?>
					<div class="notice notice-warning inline">
						<p><?php esc_html_e( 'Backups are disabled. New optimizations will not create restore points, and restore actions for images without an existing backup will be unavailable. Existing backups remain untouched.', 'vacuum-image-optimizer' ); ?></p>
					</div>
				<?php endif; ?>

				<form method="post" action="options.php" class="vacimg-settings-form">
					<?php settings_fields( CompressionSettings::OPTION_GROUP ); ?>

					<table class="form-table vacimg-form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable Backups', 'vacuum-image-optimizer' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( CompressionSettings::OPTION_NAME ); ?>[enable_backups]" value="0">
								<label class="vacimg-toggle">
									<input type="checkbox" name="<?php echo esc_attr( CompressionSettings::OPTION_NAME ); ?>[enable_backups]" value="1" aria-label="<?php esc_attr_e( 'Enable Backups', 'vacuum-image-optimizer' ); ?>" <?php checked( $backups_on ); ?>>
									<span class="vacimg-toggle__slider"></span>
								</label>
								<p class="description"><?php esc_html_e( 'Keep a copy of each original image before generating optimized formats so it can be restored later.', 'vacuum-image-optimizer' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="vacimg-backup-retention-days"><?php esc_html_e( 'Backup Retention', 'vacuum-image-optimizer' ); ?></label></th>
							<td>
								<input type="number" min="0" max="3650" step="1"
									id="vacimg-backup-retention-days"
									name="<?php echo esc_attr( CompressionSettings::OPTION_NAME ); ?>[backup_retention_days]"
									value="<?php echo esc_attr( (string) ( $settings['backup_retention_days'] ?? 0 ) ); ?>"
									class="small-text">
								<span><?php esc_html_e( 'days', 'vacuum-image-optimizer' ); ?></span>
								<p class="description"><?php esc_html_e( 'Automatically delete original backups older than this many days during the daily cleanup. Set to 0 to keep all backups indefinitely.', 'vacuum-image-optimizer' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Backup Location', 'vacuum-image-optimizer' ); ?></th>
							<td>
								<code><?php echo esc_html( '' === $backup_path ? __( 'Private backup storage unavailable', 'vacuum-image-optimizer' ) : trailingslashit( $backup_path ) ); ?></code>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Settings', 'vacuum-image-optimizer' ), 'primary vacimg-button vacimg-button--primary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}
}
