<?php

namespace App\Brainstormer;

use App\Brainstormer\Console\BstormCommand;
use App\Brainstormer\Http\ProgressRestController;
use App\Brainstormer\Http\Router;
use App\Brainstormer\Jobs\Worker;
use Illuminate\Support\ServiceProvider;

class BrainstormerServiceProvider extends ServiceProvider
{
	public function boot(): void
	{
		Router::register();
		ProgressRestController::register();
		Worker::register();

		if (defined('WP_CLI') && WP_CLI) {
			\WP_CLI::add_command('bstorm', BstormCommand::class);
		}
	}
}
