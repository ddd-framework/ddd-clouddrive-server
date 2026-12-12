<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantSecretFiles;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantStoragePrefix;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Onboarding and rotation (docs/operations.md › Tenants): prints the `resourceFingerprints` of a tenant entry from the
 * secrets mounted at `<secretsRoot>/<tenantId>/`, under the platform fingerprint key of the tenant file's platform
 * block, as the JSON the entry takes. With `--credentialFile` it prints the fingerprint of the credential in that file
 * (for `retiredCredentialFingerprints`) instead. Prints no secret; enters no tenant and opens no connection.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Multi-tenant: prints the resourceFingerprints of a tenant entry from its mounted secrets (or a retired credential\'s fingerprint)')]
class DriveTenantsFingerprint extends Command
{
    public const string COMMAND_NAME = 'app:drive:tenants:fingerprint';

    protected function configure(): void
    {
        $this
            ->addArgument('tenantId', InputArgument::REQUIRED, 'The tenant id (its secret directory below secretsRoot)')
            ->addOption('credentialFile', null, InputOption::VALUE_REQUIRED, 'Print the fingerprint of the credential in this file (retiredCredentialFingerprints)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!DriveTenantRegistryLoader::isMultiTenantMode()) {
            $output->writeln('<error>Fingerprints belong to multi-tenant mode (no tenant file).</error>');
            return Command::FAILURE;
        }
        $tenantId = (string)$input->getArgument('tenantId');
        if (preg_match(DriveTenant::ID_PATTERN, $tenantId) !== 1) {
            $output->writeln('<error>The tenant id does not follow the id rule.</error>');
            return Command::FAILURE;
        }
        $driveTenantPlatform = DriveTenantRegistryLoader::getCurrentRegistry()->platform;
        $fingerprintKey = DriveTenantSecretFiles::readDirectory($driveTenantPlatform->platformSecretsDirectory, [DriveTenantFingerprints::FINGERPRINT_KEY_FILE])
            ->findValue(DriveTenantFingerprints::FINGERPRINT_KEY_FILE);
        if ($fingerprintKey === null || strlen($fingerprintKey) < DriveTenantFingerprints::MIN_FINGERPRINT_KEY_BYTES) {
            $output->writeln('<error>The platform secret directory holds no usable ' . DriveTenantFingerprints::FINGERPRINT_KEY_FILE . '.</error>');
            return Command::FAILURE;
        }
        $credentialFile = $input->getOption('credentialFile');
        if (is_string($credentialFile) && $credentialFile !== '') {
            $credential = is_file($credentialFile) ? trim((string)file_get_contents($credentialFile)) : '';
            if ($credential === '') {
                $output->writeln('<error>The credential file is missing or empty.</error>');
                return Command::FAILURE;
            }
            $output->writeln(DriveTenantFingerprints::buildCredentialFingerprint($fingerprintKey, $credential));
            return Command::SUCCESS;
        }
        $driveTenantSecretFiles = DriveTenantSecretFiles::readDirectory(rtrim($driveTenantPlatform->secretsRoot, '/') . '/' . $tenantId, DriveTenantSecretFiles::TENANT_FILE_NAMES);
        $storagePrefixProblem = DriveTenantStoragePrefix::findProblem((string)$driveTenantSecretFiles->findValue(DriveTenantStoragePrefix::SECRET_FILE_NAME));
        if ($storagePrefixProblem !== null) {
            $output->writeln('<error>The tenant\'s key prefix is refused: ' . $storagePrefixProblem . '.</error>');
            return Command::FAILURE;
        }
        $databaseFingerprint = DriveTenantFingerprints::buildDatabaseFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles);
        $directDatabaseFingerprint = DriveTenantFingerprints::buildDirectDatabaseFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles);
        $bucketFingerprint = DriveTenantFingerprints::buildBucketFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles);
        if ($databaseFingerprint === null || $directDatabaseFingerprint === null || $bucketFingerprint === null) {
            $output->writeln('<error>The secret directory of the tenant lacks db/host, db/port, db/directHost, db/directPort, db/database, storage/url or storage/bucket.</error>');
            return Command::FAILURE;
        }
        $output->writeln((string)json_encode(['resourceFingerprints' => ['database' => $databaseFingerprint, 'directDatabase' => $directDatabaseFingerprint, 'bucket' => $bucketFingerprint]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return Command::SUCCESS;
    }
}
