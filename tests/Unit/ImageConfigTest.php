<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A rollout never cuts a running download or upload (docs/operations.md › Rollout): the image stops with SIGQUIT,
 * which both FPM and nginx take as "finish what runs, accept nothing new"; FPM waits `process_control_timeout`, nginx
 * `worker_shutdown_timeout`, both below the pod's `terminationGracePeriodSeconds`.
 */
class ImageConfigTest extends TestCase
{
    protected const string DOCKER_DIRECTORY = __DIR__ . '/../../docker';

    public function testFpmWaitsForItsChildren(): void
    {
        $fpmSettings = parse_ini_file(static::DOCKER_DIRECTORY . '/php-fpm.conf', true, INI_SCANNER_RAW);
        $this->assertIsArray($fpmSettings);
        $this->assertSame('120s', $fpmSettings['global']['process_control_timeout'] ?? null);
    }

    public function testNginxFinishesRunningRequests(): void
    {
        $this->assertMatchesRegularExpression('/^worker_shutdown_timeout 120s;$/m', (string)file_get_contents(static::DOCKER_DIRECTORY . '/nginx.conf'));
    }

    public function testTheImageStopsGracefully(): void
    {
        $this->assertMatchesRegularExpression('/^STOPSIGNAL SIGQUIT$/m', (string)file_get_contents(static::DOCKER_DIRECTORY . '/../Dockerfile'));
        $entrypoint = (string)file_get_contents(static::DOCKER_DIRECTORY . '/entrypoint.sh');
        $this->assertStringContainsString("trap 'kill -QUIT \$(jobs -p) 2>/dev/null' TERM QUIT", $entrypoint, 'the local web role passes the stop on');
    }

    public function testTheImageInstallsTheCommittedLock(): void
    {
        $dockerfile = (string)file_get_contents(static::DOCKER_DIRECTORY . '/../Dockerfile');
        $this->assertMatchesRegularExpression('/^COPY composer\.json composer\.lock \.\/$/m', $dockerfile);
        $this->assertMatchesRegularExpression('/^RUN composer install --no-dev /m', $dockerfile);
        $this->assertMatchesRegularExpression('/^FROM scratch AS lock-file$/m', $dockerfile, 'the lock is resolved on the image\'s PHP');
        $this->assertDoesNotMatchRegularExpression('/^RUN composer update(?!.*--no-install)/m', $dockerfile);
    }

    public function testTheReleaseReachesTheEnvironment(): void
    {
        $dockerfile = (string)file_get_contents(static::DOCKER_DIRECTORY . '/../Dockerfile');
        $this->assertMatchesRegularExpression('/^ARG APP_RELEASE=dev$/m', $dockerfile);
        $this->assertMatchesRegularExpression('/^ENV APP_RELEASE=\$\{APP_RELEASE\}$/m', $dockerfile);
    }

    public function testTheConverterRunsAsItsOwnUid(): void
    {
        $dockerfile = (string)file_get_contents(static::DOCKER_DIRECTORY . '/../Dockerfile');
        $this->assertMatchesRegularExpression('/-DCONVERTER_UID=\$\{CONVERTER_UID\} -DCONVERTER_GID=\$\{CONVERTER_GID\}/', $dockerfile, 'the identity is compiled in, never an argument');
        $this->assertMatchesRegularExpression('/setcap cap_setuid,cap_setgid=p \/usr\/local\/libexec\/clouddrive\/clouddrive-converter-run/', $dockerfile, 'permitted only: a container that drops them still starts the runner');
        $this->assertMatchesRegularExpression('/chmod 0750 \/usr\/local\/libexec\/clouddrive\/clouddrive-converter-run/', $dockerfile, 'only www-data may run it');
        $this->assertMatchesRegularExpression('/usermod --append --groups clouddrive-converter www-data/', $dockerfile);
        $runnerSource = (string)file_get_contents(static::DOCKER_DIRECTORY . '/converter-runner/clouddrive-converter-run.c');
        $this->assertStringContainsString('PR_SET_CHILD_SUBREAPER', $runnerSource);
        $this->assertStringContainsString('kill(-1, SIGKILL)', $runnerSource);
    }

    public function testTheImageShipsThePdfTools(): void
    {
        $dockerfile = (string)file_get_contents(static::DOCKER_DIRECTORY . '/../Dockerfile');
        $this->assertGreaterThan(0, preg_match_all('/apt-get install -y --no-install-recommends(.*?)&&/s', $dockerfile, $installMatches));
        $installedPackages = preg_split('/[\s\\\\]+/', implode(' ', $installMatches[1]), -1, PREG_SPLIT_NO_EMPTY);
        // poppler-utils: pdftotext (the content index) and pdftoppm (the previews of PDFs); bubblewrap for their sandbox
        $this->assertContains('poppler-utils', $installedPackages);
        $this->assertContains('bubblewrap', $installedPackages);
    }
}
