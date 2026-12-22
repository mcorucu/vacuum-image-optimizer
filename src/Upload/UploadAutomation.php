<?php
/**
 * Upload automation for new media attachments.
 *
 * @package VacuumImageOptimizer\Upload
 */

namespace VacuumImageOptimizer\Upload;

use VacuumImageOptimizer\Engine\AVIFGenerator;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Frontend\ResponsiveDerivativeGenerator;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Settings\CompressionSettings;
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
use VacuumImageOptimizer\Utils\ImageFormat;

defined( 'ABSPATH' ) || exit;

/**
 * Detects newly uploaded JPEG/PNG/WebP attachments and auto-processes them safely.
 */
class UploadAutomation {

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether this request is creating an attachment for the Core client-side media pipeline.
	 *
	 * @var bool
	 */
	private bool $client_side_media_create = false;

	/**
	 * Operations to run after attachment metadata is persisted.
	 *
	 * @var array<int, array{operation: string, metadata: array<string, mixed>}>
	 */
	private array $pending_metadata_after_save = [];

	/**
	 * Queue manager.
	 *
	 * @var QueueManager
	 */
	private QueueManager $queue_manager;

	/**
	 * WebP generator.
	 *
	 * @var WebPGenerator
	 */
	private WebPGenerator $webp_generator;

	/**
	 * AVIF generator.
	 *
	 * @var AVIFGenerator
	 */
	private AVIFGenerator $avif_generator;

	/**
	 * Responsive derivative generator.
	 *
	 * @var ResponsiveDerivativeGenerator
	 */
	private ResponsiveDerivativeGenerator $responsive_generator;

	/**
	 * Constructor.
	 *
	 * @param QueueManager|null  $queue_manager Queue manager.
	 * @param WebPGenerator|null $webp_generator WebP generator.
	 * @param AVIFGenerator|null $avif_generator AVIF generator.
	 */
	public function __construct( ?QueueManager $queue_manager = null, ?WebPGenerator $webp_generator = null, ?AVIFGenerator $avif_generator = null ) {
		$this->queue_manager       = $queue_manager ?? new QueueManager();
		$this->webp_generator      = $webp_generator ?? new WebPGenerator();
		$this->avif_generator      = $avif_generator ?? new AVIFGenerator();
		$this->responsive_generator = new ResponsiveDerivativeGenerator();
	}

	/**
	 * Register upload hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		// WordPress 7.1 passes a third create/update context. The update pass is the
		// completion signal for client-side sub-size sideloads.
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'handle_attachment_metadata' ], 20, 3 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'track_client_side_media_create' ], 10, 3 );
		add_action( 'added_post_meta', [ $this, 'process_after_attachment_metadata_saved' ], 20, 4 );
		add_action( 'updated_post_meta', [ $this, 'process_after_attachment_metadata_saved' ], 20, 4 );
		add_action( 'shutdown', array( $this, 'process_pending_metadata_on_shutdown' ), PHP_INT_MAX );
	}

	/**
	 * Detect a Core client-side media attachment creation request.
	 *
	 * @param mixed $response REST response, if already set.
	 * @param mixed $handler REST route callback.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public function track_client_side_media_create( $response, $handler, $request ) {
		$this->client_side_media_create = $request instanceof \WP_REST_Request
			&& 'POST' === $request->get_method()
			&& '/wp/v2/media' === $request->get_route()
			&& false === $request->get_param( 'generate_sub_sizes' );

		return $response;
	}

	/**
	 * Handle an attachment after WordPress has generated its metadata.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata.
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $context Metadata lifecycle context: create or update.
	 * @return array<string, mixed>
	 */
	public function handle_attachment_metadata( array $metadata, int $attachment_id, string $context = 'create' ): array {
		$attachment_id = absint( $attachment_id );
		$context       = in_array( $context, array( 'create', 'update' ), true ) ? $context : 'create';

		try {
			if ( ! CompressionSettings::is_auto_optimize_uploads_enabled() ) {
				return $metadata;
			}

			if ( ! $this->is_supported_upload( $attachment_id ) ) {
				$this->mark_auto_skipped( $attachment_id );
				return $metadata;
			}

			$auto_status = sanitize_key( (string) get_post_meta( $attachment_id, '_vacimg_auto_status', true ) );
			$processed   = sanitize_key( (string) get_post_meta( $attachment_id, '_vacimg_auto_processed', true ) );

			// Core creates the attachment before the client-side sub-size sideload and finalize requests.
			if ( 'create' === $context && $this->client_side_media_create ) {
				if ( ! in_array( $auto_status, array( 'optimized', 'skipped', 'failed' ), true ) ) {
					$this->mark_waiting_for_metadata( $attachment_id );
				}
				return $metadata;
			}

			if ( ! $this->has_finalized_metadata( $metadata ) ) {
				$this->mark_waiting_for_metadata( $attachment_id );
				return $metadata;
			}

			// A finalized update may add new physical sizes after an earlier optimization.
			if ( 'optimized' === $auto_status ) {
				$this->pending_metadata_after_save[ $attachment_id ] = array(
					'operation' => 'reconcile',
					'metadata'  => $metadata,
				);
				return $metadata;
			}

			// A queued job owns this attachment; a failed or skipped upload stays untouched.
			if ( 'queue' === $processed || 'failed' === $auto_status || 'skipped' === $auto_status ) {
				return $metadata;
			}

			$this->pending_metadata_after_save[ $attachment_id ] = array(
				'operation' => 'process',
				'metadata'  => $metadata,
			);
		} catch ( \Throwable $throwable ) {
			$this->store_failure( $attachment_id, $throwable->getMessage() );
		}

		return $metadata;
	}

	/**
	 * Process an attachment after WordPress has persisted its metadata row.
	 *
	 * @param int    $meta_id Metadata row ID.
	 * @param int    $object_id Attachment ID.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $meta_value Metadata value.
	 * @return void
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Core supplies the saved meta value, but the persisted row is reloaded and validated.
	public function process_after_attachment_metadata_saved( $meta_id, $object_id, $meta_key, $meta_value ): void {
		$attachment_id = absint( $object_id );
		if ( '_wp_attachment_metadata' !== $meta_key || 0 === $attachment_id || ! is_array( maybe_unserialize( $meta_value ) ) || ! isset( $this->pending_metadata_after_save[ $attachment_id ] ) ) {
			return;
		}

		$pending = $this->pending_metadata_after_save[ $attachment_id ];
		unset( $this->pending_metadata_after_save[ $attachment_id ] );
		$this->process_finalized_attachment( $attachment_id, $pending );
	}

	/**
	 * Reconcile finalized uploads whose last Core metadata write preceded the final metadata filter.
	 *
	 * WordPress can persist the final sub-size metadata before `wp_generate_attachment_metadata`
	 * returns. When the final metadata write is identical, the post-meta hooks do not run again.
	 * The shutdown hook runs after the upload request has completed all Core metadata writes.
	 *
	 * @return void
	 */
	public function process_pending_metadata_on_shutdown(): void {
		foreach ( array_keys( $this->pending_metadata_after_save ) as $attachment_id ) {
			$pending = $this->pending_metadata_after_save[ $attachment_id ];
			unset( $this->pending_metadata_after_save[ $attachment_id ] );
			$this->process_finalized_attachment( absint( $attachment_id ), $pending );
		}
	}

	/**
	 * Process an attachment only after persisted metadata matches Core's finalized result.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $pending Pending operation and expected metadata.
	 * @return void
	 */
	private function process_finalized_attachment( int $attachment_id, array $pending ): void {
		try {
			$metadata          = (array) wp_get_attachment_metadata( $attachment_id );
			$expected_metadata = isset( $pending['metadata'] ) && is_array( $pending['metadata'] ) ? $pending['metadata'] : array();
			$operation         = sanitize_key( (string) ( $pending['operation'] ?? 'process' ) );

			if ( ! $this->has_finalized_metadata( $metadata ) || array() === $expected_metadata || maybe_serialize( $metadata ) !== maybe_serialize( $expected_metadata ) ) {
				if ( 'optimized' !== get_post_meta( $attachment_id, '_vacimg_auto_status', true ) ) {
					$this->mark_waiting_for_metadata( $attachment_id );
				}
				return;
			}

			if ( ! $this->is_supported_upload( $attachment_id ) ) {
				$this->mark_auto_skipped( $attachment_id );
				return;
			}

			if ( 'reconcile' === $operation || 'optimized' === get_post_meta( $attachment_id, '_vacimg_auto_status', true ) ) {
				$this->responsive_generator->generate( $attachment_id, $metadata );
				return;
			}

			$processed   = sanitize_key( (string) get_post_meta( $attachment_id, '_vacimg_auto_processed', true ) );
			$auto_status = sanitize_key( (string) get_post_meta( $attachment_id, '_vacimg_auto_status', true ) );
			if ( 'queue' === $processed || in_array( $auto_status, array( 'failed', 'skipped' ), true ) ) {
				return;
			}

			$mode = CompressionSettings::get_auto_optimize_mode();
			if ( 'immediate' === $mode && ! CompressionSettings::is_safe_mode_enabled() ) {
				$this->process_immediately( $attachment_id, $metadata );
				return;
			}

			$this->queue_attachment( $attachment_id );
		} catch ( \Throwable $throwable ) {
			$this->store_failure( $attachment_id, $throwable->getMessage() );
		}
	}

	/**
	 * Check whether metadata contains a finalized attachment description.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata.
	 * @return bool
	 */
	private function has_finalized_metadata( array $metadata ): bool {
		return isset( $metadata['file'], $metadata['width'], $metadata['height'], $metadata['sizes'] )
			&& is_array( $metadata['sizes'] )
			&& absint( $metadata['width'] ) > 0
			&& absint( $metadata['height'] ) > 0;
	}

	/**
	 * Mark a client-side upload as waiting for Core finalization without scheduling a timed job.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function mark_waiting_for_metadata( int $attachment_id ): void {
		update_post_meta( $attachment_id, '_vacimg_status', 'pending' );
		update_post_meta( $attachment_id, '_vacimg_auto_status', 'awaiting_metadata' );
		update_post_meta( $attachment_id, '_vacimg_auto_processed', 'deferred' );
		update_post_meta( $attachment_id, '_vacimg_delivery_state', 'pending' );
	}

	/**
	 * Add a supported attachment to the queue.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function queue_attachment( int $attachment_id ): void {
		update_post_meta( $attachment_id, '_vacimg_status', 'pending' );
		update_post_meta( $attachment_id, '_vacimg_auto_status', 'pending' );

		if ( $this->queue_manager->add_attachment( $attachment_id ) ) {
			update_post_meta( $attachment_id, '_vacimg_auto_processed', 'queue' );
			return;
		}
	}

	/**
	 * Generate WebP immediately for a supported upload.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $metadata Finalized attachment metadata.
	 * @return void
	 */
	private function process_immediately( int $attachment_id, array $metadata = [] ): void {
		$attachment_id = absint( $attachment_id );
		if ( ! AttachmentOperationLock::acquire( $attachment_id ) ) {
			$this->store_failure( $attachment_id, __( 'Automatic WebP generation failed.', 'vacuum-image-optimizer' ) );
			return;
		}

		try {
			$this->process_immediately_locked( $attachment_id, $metadata );
		} finally {
			AttachmentOperationLock::release( $attachment_id );
		}
	}

	/**
	 * Process the full immediate upload chain under one operation lock.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $metadata Finalized attachment metadata.
	 * @return void
	 */
	private function process_immediately_locked( int $attachment_id, array $metadata = [] ): void {
		$result = $this->webp_generator->generate( $attachment_id );

		if ( ! empty( $result['success'] ) ) {
			$this->maybe_generate_avif( $attachment_id );
			$this->responsive_generator->generate( $attachment_id, $metadata );
			$this->mark_auto_processed( $attachment_id, 'optimized' );
			return;
		}

		$message = isset( $result['message'] ) ? (string) $result['message'] : __( 'Automatic WebP generation failed.', 'vacuum-image-optimizer' );
		$this->store_failure( $attachment_id, $message );
	}

	/**
	 * Generate AVIF alongside WebP when enabled, without breaking WebP success.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function maybe_generate_avif( int $attachment_id ): void {
		if ( ! CompressionSettings::is_avif_enabled() ) {
			return;
		}

		try {
			$this->avif_generator->generate( $attachment_id );
		} catch ( \Throwable $throwable ) {
			update_post_meta( $attachment_id, '_vacimg_avif_error_message', sanitize_text_field( $throwable->getMessage() ) );
		}
	}

	/**
	 * Check whether an attachment is an eligible upload.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function is_supported_upload( int $attachment_id ): bool {
		if ( 0 === $attachment_id ) {
			return false;
		}

		$post = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return false;
		}

		return ImageFormat::is_supported_source_attachment( $attachment_id );
	}

	/**
	 * Store successful automation metadata.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mode Automation mode.
	 * @return void
	 */
	private function mark_auto_processed( int $attachment_id, string $mode ): void {
		$now = current_time( 'mysql' );

		update_post_meta( $attachment_id, '_vacimg_auto_processed', sanitize_key( $mode ) );
		update_post_meta( $attachment_id, '_vacimg_auto_status', sanitize_key( $mode ) );
		update_post_meta( $attachment_id, '_vacimg_auto_processed_at', $now );
		update_option( 'vacimg_last_auto_processed_at', $now );
	}

	/**
	 * Store a safe failure record without interrupting upload flow.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $message Error message.
	 * @return void
	 */
	private function store_failure( int $attachment_id, string $message ): void {
		if ( 0 === $attachment_id ) {
			return;
		}

		update_post_meta( $attachment_id, '_vacimg_status', 'error' );
		update_post_meta( $attachment_id, '_vacimg_auto_status', 'failed' );
		update_post_meta( $attachment_id, '_vacimg_error_message', sanitize_text_field( $message ) );
	}

	/** Mark an ineligible automatic upload without interrupting its upload flow. */
	private function mark_auto_skipped( int $attachment_id ): void {
		if ( 0 === $attachment_id ) {
			return;
		}

		update_post_meta( $attachment_id, '_vacimg_status', 'skipped' );
		update_post_meta( $attachment_id, '_vacimg_auto_status', 'skipped' );
		update_post_meta( $attachment_id, '_vacimg_error_message', ImageFormat::get_skip_reason( $attachment_id ) );
	}
}
