<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
( new \VacuumImageOptimizer\Queue\QueueManager() )->start_queue();
