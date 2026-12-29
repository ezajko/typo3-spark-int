<?php

declare(strict_types=1);

namespace RootBa\SparkInt\ViewHelpers;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Generates a signed TYPO3 file dump URL for a FAL file or file reference.
 */
final class FileDownloadUrlViewHelper extends AbstractViewHelper
{
    protected $escapeOutput = false;

    public function initializeArguments(): void
    {
        $this->registerArgument('file', FileInterface::class, 'File or file reference to link', true);
        $this->registerArgument('download', 'bool', 'Force download disposition', false, true);
    }

    public function render(): string
    {
        $file = $this->arguments['file'];
        if (!$file instanceof FileInterface) {
            return '';
        }

        $parameters = ['eID' => 'dumpFile'];
        if ($file instanceof FileReference) {
            $parameters['t'] = 'r';
            $parameters['r'] = $file->getUid();
        } elseif ($file instanceof File) {
            $parameters['t'] = 'f';
            $parameters['f'] = $file->getUid();
        } else {
            return '';
        }

        if ((bool)$this->arguments['download']) {
            $parameters['dl'] = 1;
        }

        $hashService = GeneralUtility::makeInstance(HashService::class);
        $parameters['token'] = $hashService->hmac(implode('|', $parameters), 'resourceStorageDumpFile');

        $url = GeneralUtility::locationHeaderUrl(
            PathUtility::getAbsoluteWebPath(Environment::getPublicPath() . '/index.php')
        ) . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);

        return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
