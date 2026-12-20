<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
\VacuumImageOptimizer\Plugin::instance();
$id=(int)getenv('S02C_ATTACHMENT_ID');
$started=(string)getenv('S02C_DELETE_STARTED');
$done=(string)getenv('S02C_DELETE_DONE');
file_put_contents($started,'started '.getmypid());
wp_delete_attachment($id,true);
file_put_contents($done,'done');
global $wpdb;
$table=$wpdb->prefix.'vacimg_queue';
$count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d",$id));
echo 'S02C_DELETE '.wp_json_encode(['attachment_exists'=>(bool)get_post($id),'queue_rows'=>$count,'source_exists'=>is_file((string)get_attached_file($id))]).PHP_EOL;
if (get_post($id) || $count!==0) { WP_CLI::halt(1); }
