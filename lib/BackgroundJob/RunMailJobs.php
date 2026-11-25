<?php

declare(strict_types=1);

namespace OCA\Tidings\BackgroundJob;

use OCA\Tidings\Service\MailJobs;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Runs due snoozes, reminders and scheduled-mail filing on every cron run. */
class RunMailJobs extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private MailJobs $jobs,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->jobs->runDue();
	}
}
