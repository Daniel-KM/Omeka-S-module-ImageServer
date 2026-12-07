<?php declare(strict_types=1);

/*
 * Copyright 2015-2026 Daniel Berthereau
 * Copyright 2016-2017 BibLibre
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software. You can use, modify and/or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software’s author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user’s attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software’s suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace ImageServer\Controller;

use Access\Mvc\Controller\Plugin\IsAllowedMediaContent;
use Common\Stdlib\PsrMessage;
use IiifServer\Controller\IiifServerControllerTrait;
use ImageServer\ImageServer\ImageServer;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;

/**
 * The Image controller class.
 *
 * @todo Move all image processing stuff in Image Server.
 *
 * @package ImageServer
 */
class ImageController extends AbstractActionController
{
    use IiifServerControllerTrait {
        idAction as protected traitIdAction;
        infoAction as protected traitInfoAction;
    }

    /**
     * The requested page of a pdf, from 1, or 0.
     *
     * @var int
     */
    protected $pdfPage = 0;

    /**
     * The image of the requested page of a pdf.
     *
     * @var array|null
     */
    protected $pdfPageSource;

    /**
     * @var \Access\Mvc\Controller\Plugin\IsAllowedMediaContent
     */
    protected $isAllowedMediaContent;

    /**
     * @var string
     */
    protected $routeInfo = 'imageserver/info';

    /**
     * Standard and common Iiif image media types.
     *
     * @var array
     */
    protected $mediaTypes = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'tif' => 'image/tiff',
        'gif' => 'image/gif',
        'pdf' => 'application/pdf',
        'jp2' => 'image/jp2',
        'webp' => 'image/webp',
    ];

    /**
     * @var ViewModel
     */
    protected $_view;

    public function __construct(
        ?string $basePath,
        ?IsAllowedMediaContent $isAllowedMediaContent
    ) {
        $this->basePath = $basePath;
        $this->isAllowedMediaContent = $isAllowedMediaContent;
    }

    /**
     * Extract the page of a pdf from the identifier ("file.pdf;2").
     */
    public function onDispatch(\Laminas\Mvc\MvcEvent $e)
    {
        $routeMatch = $e->getRouteMatch();
        $identifier = (string) $routeMatch->getParam('id');
        [$identifier, $this->pdfPage] = \ImageServer\Mvc\Controller\Plugin\PdfPage::parseIdentifier(rawurldecode($identifier));
        if ($this->pdfPage) {
            $routeMatch->setParam('id', $identifier);
        }
        return parent::onDispatch($e);
    }

    public function idAction()
    {
        if (!$this->pdfPage) {
            return $this->traitIdAction();
        }
        $media = $this->fetchResource('media');
        if (!$media) {
            return $this->errorResponse(new PsrMessage(
                'Media "{media_id}" not found.', // @translate
                ['media_id' => $this->params('id')]
            ), \Laminas\Http\Response::STATUS_CODE_404);
        }
        $url = $this->viewHelpers()->get('iiifMediaUrl')
            ->__invoke($media, 'imageserver/info', $this->requestedVersionMedia(), ['page' => $this->pdfPage]);
        // The specification requires a 303 redirect to the info.json.
        return $this->redirect()->toUrl($url)->setStatusCode(303);
    }

    /**
     * Info of an image, or of a page of a pdf rendered as an image.
     */
    public function infoAction()
    {
        if (!$this->pdfPage) {
            return $this->traitInfoAction();
        }

        $media = $this->fetchResource('media');
        $source = $media ? $this->preparePdfPage($media) : null;
        if (!$source) {
            return $this->errorResponse(new PsrMessage(
                'Page {page} of media "{media_id}" not found.', // @translate
                ['page' => $this->pdfPage, 'media_id' => $this->params('id')]
            ), \Laminas\Http\Response::STATUS_CODE_404);
        }

        $version = $this->requestedVersionMedia();
        $id = $this->viewHelpers()->get('iiifMediaUrl')
            ->__invoke($media, 'imageserver/id', $version, ['page' => $this->pdfPage]);
        $width = $source['width'];
        $height = $source['height'];

        // The tiles are extracted dynamically from the rendered page.
        $scaleFactors = [1];
        while (max($width, $height) / end($scaleFactors) > 256) {
            $scaleFactors[] = end($scaleFactors) * 2;
        }
        $sizes = [];
        foreach (array_reverse($scaleFactors) as $factor) {
            $sizes[] = ['width' => (int) ceil($width / $factor), 'height' => (int) ceil($height / $factor)];
        }
        $tiles = [['width' => 256, 'height' => 256, 'scaleFactors' => $scaleFactors]];

        $info = $version === '3'
            ? [
                '@context' => 'http://iiif.io/api/image/3/context.json',
                'id' => $id,
                'type' => 'ImageService3',
                'protocol' => 'http://iiif.io/api/image',
                'profile' => 'level2',
                'width' => $width,
                'height' => $height,
                'sizes' => $sizes,
                'tiles' => $tiles,
            ]
            : [
                '@context' => 'http://iiif.io/api/image/2/context.json',
                '@id' => $id,
                'protocol' => 'http://iiif.io/api/image',
                'width' => $width,
                'height' => $height,
                'sizes' => $sizes,
                'tiles' => $tiles,
                'profile' => ['http://iiif.io/api/image/2/level2.json'],
            ];

        $this->getResponse()->getHeaders()
            ->addHeaderLine('Cache-Control', 'public, max-age=86400, s-maxage=604800');

        return $this->iiifImageJsonLd($info, $version);
    }

    /**
     * Get the rendered image of the requested page of a pdf.
     */
    protected function preparePdfPage(AbstractResourceEntityRepresentation $media): ?array
    {
        $this->pdfPageSource = $this->pdfPage()->render($media, $this->pdfPage);
        return $this->pdfPageSource;
    }

    /**
     * Resolve a IIIF identifier to the internal storage filename.
     *
     * Used by an external image server (Cantaloupe) delegate to map a clean or
     * ark identifier to the original file, so the file extension and the
     * internal storage name stay hidden from the public IIIF url. Restricted to
     * trusted ips. Images only: audio and video are served by Iiif Server.
     */
    public function resolveAction()
    {
        if (!$this->isTrustedResolverClient()) {
            return $this->resolverResponse('', \Laminas\Http\Response::STATUS_CODE_403);
        }

        $identifier = (string) $this->params()->fromQuery('identifier', '');
        if ($identifier === '') {
            return $this->resolverResponse('', \Laminas\Http\Response::STATUS_CODE_404);
        }

        // Reuse the shared resolver, which handles every identifier scheme
        // (clean/ark, media id, storage id, filename with extension).
        $this->getEvent()->getRouteMatch()->setParam('id', $identifier);
        $media = $this->fetchResource('media');
        if (!$media instanceof MediaRepresentation || !$this->isImageResource($media)) {
            return $this->resolverResponse('', \Laminas\Http\Response::STATUS_CODE_404);
        }

        return $this->resolverResponse((string) $media->filename());
    }

    protected function isTrustedResolverClient(): bool
    {
        $ips = array_filter(array_map(
            'trim',
            explode(',', (string) $this->settings()->get('imageserver_external_resolver_ips', ''))
        ));
        return $ips && in_array($_SERVER['REMOTE_ADDR'] ?? '', $ips, true);
    }

    protected function resolverResponse(string $content, int $statusCode = 200)
    {
        $response = $this->getResponse();
        $response->setStatusCode($statusCode);
        $response->getHeaders()->addHeaderLine('Content-Type', 'text/plain; charset=utf-8');
        $response->setContent($content);
        return $response;
    }

    /**
     * Returns sized image for the current file.
     *
     * @see \Access\Controller\AccessFileController::sendFile()
     * @see \DerivativeMedia\Controller\IndexController::sendFile()
     * @see \Statistics\Controller\DownloadController::sendFile()
     * and
     * @see \ImageServer\Controller\ImageController::fetchAction()
     */
    public function fetchAction()
    {
        /** @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $media */
        $media = $this->fetchResource('media');
        if (!$media) {
            return $this->errorResponse(new PsrMessage(
                'Media "{media_id}" not found.', // @translate
                ['media_id' => $this->params('id')]
            ), \Laminas\Http\Response::STATUS_CODE_404);
        }

        /**
         * @var \Laminas\Http\PhpEnvironment\Response $response
         * @var \Laminas\Http\Headers $headers
         */
        $response = $this->getResponse();
        $headers = $response->getHeaders();

        // A page of a pdf is rendered as an image.
        if ($this->pdfPage && !$this->preparePdfPage($media)) {
            return $this->errorResponse(new PsrMessage(
                'Page {page} of media "{media_id}" not found.', // @translate
                ['page' => $this->pdfPage, 'media_id' => $media->id()]
            ), \Laminas\Http\Response::STATUS_CODE_404);
        }

        // Check if the original file is an image.
        if (!$this->pdfPageSource && strpos($media->mediaType(), 'image/') !== 0) {
            return $this->errorResponse(new PsrMessage(
                'The media "{media_id}" is not an image', // @translate
                ['media_id' => $media->id()]
            ), \Laminas\Http\Response::STATUS_CODE_501);
        }

        $this->requestedVersionMedia();

        // Compatibility with module Access: rights should be checked for the
        // file, not only for the media.
        if ($this->isAllowedMediaContent
            && !$this->settings()->get('iiifserver_access_resource_skip')
            && !$this->isAllowedMediaContent->__invoke($media)
        ) {
            // Manage custom asset file from the theme.
            $viewHelpers = $this->viewHelpers();
            $assetUrl = $viewHelpers->get('assetUrl');
            $fileUrl = $assetUrl('img/locked-file.png', 'Access', true, true, true);
            $headers
                ->addHeaderLine('Content-Transfer-Encoding: binary')
                // ->addHeaderLine(sprintf('Content-Length: %s', $filesize))
                ->addHeaderLine('Content-Type', 'image/png');

            // Redirect (302/307) to the url of the file.
            return $this->redirect()->toUrl($fileUrl);
        }

        // Check, clean and optimize and fill values according to the request.
        $this->_view = new ViewModel;
        $transform = $this->cleanRequest($media);
        if (empty($transform)) {
            // The message is set in view.
            return $this->errorResponse((string) $this->_view->getVariable('message'), \Laminas\Http\Response::STATUS_CODE_400);
        }

        $settings = $this->settings();

        // Aggregate the requested zone of the image when the module Analytics
        // records the segments (heat map of the most viewed zones).
        $this->recordAnalyticsSegment($media, $transform);

        // Now, process the requested transformation if needed.
        $imageUrl = '';
        $imagePath = '';

        // A page of a pdf is always transformed from its rendered image.
        if ($this->pdfPageSource) {
            $imagePath = $this->imageServer()->transform($transform);
        }

        // A quick check when there is no transformation.
        elseif ($transform['region']['feature'] == 'full'
            && $transform['size']['feature'] == 'max'
            && $transform['mirror']['feature'] == 'default'
            && $transform['rotation']['feature'] == 'noRotation'
            && $transform['quality']['feature'] == 'default'
            && $transform['format']['feature'] == $media->mediaType()
        ) {
            // The transform set the source as original or thumbnail url.
            $imageUrl = $transform['source']['type'] === 'original'
                ? $media->originalUrl()
                : $media->thumbnailUrl($transform['source']['type']);
        }

        // A transformation is needed.
        else {
            // Quick check if an Omeka derivative is appropriate.
            $pretiled = $this->useOmekaDerivative($media, $transform);
            if ($pretiled) {
                // Check if a light transformation is needed.
                if ($transform['size']['feature'] != 'max'
                    || $transform['mirror']['feature'] != 'default'
                    || $transform['rotation']['feature'] != 'noRotation'
                    || $transform['quality']['feature'] != 'default'
                    || $transform['format']['feature'] != $pretiled['media_type']
                ) {
                    $args = $transform;
                    $args['source']['filepath'] = $pretiled['filepath'];
                    $args['source']['media_type'] = $pretiled['media_type'];
                    $args['source']['width'] = $pretiled['width'];
                    $args['source']['height'] = $pretiled['height'];
                    $args['region']['feature'] = 'full';
                    $args['region']['x'] = 0;
                    $args['region']['y'] = 0;
                    $args['region']['width'] = $pretiled['width'];
                    $args['region']['height'] = $pretiled['height'];
                    $imagePath = $this->imageServer()->transform($args);
                }
                // No transformation.
                else {
                    $imageUrl = $media->thumbnailUrl($pretiled['derivativeType']);
                }
            }

            // Check if another image can be used.
            else {
                // Check if the image is pre-tiled.
                $pretiled = $this->usePreTiled($media, $transform);
                // Pyramidal TIFF/JP2 pre-tiles are only readable by vips:
                // GD and Imagick choke on them. When the effective imager
                // is not vips, fall through to the dynamic branch (which
                // will use the original).
                if ($pretiled
                    && in_array($pretiled['source']['media_type'] ?? '', ['image/tiff', 'image/jp2'], true)
                    && !$this->isVipsImager($transform)
                ) {
                    $pretiled = null;
                }
                if ($pretiled) {
                    // Warning: Currently, the tile server does not manage
                    // regions or special size, so it is possible to process the
                    // crop of an overlap in one transformation.

                    // Check if a light transformation is needed (all except
                    // extraction of the region).
                    if (($pretiled['source']['overlap'] && !$pretiled['cell']['isSingleCell'])
                        || $transform['mirror']['feature'] != 'default'
                        || $transform['rotation']['feature'] != 'noRotation'
                        || $transform['quality']['feature'] != 'default'
                        || $transform['format']['feature'] != $pretiled['source']['media_type']
                    ) {
                        $args = $transform;
                        $args['source'] = $pretiled['source'];
                        // Tiled sources have no EXIF rotation.
                        $args['source']['skip_autorot'] = true;
                        $args['region'] = $pretiled['region'];
                        $args['size'] = $pretiled['size'];
                        $imagePath = $this->imageServer()->transform($args);
                    }
                    // No transformation.
                    else {
                        $imageUrl = $pretiled['source']['fileurl'];
                    }
                }

                // The image needs to be transformed dynamically.
                else {
                    // Pyramidal TIFF/JP2 tiled sources are only readable by
                    // vips; GD/Imagick choke on them.
                    $tiledSource = null;
                    if ($this->isVipsImager($transform)) {
                        $tileDir = $settings->get('imageserver_image_tile_dir', 'tile');
                        $config = $this->getEvent()->getApplication()
                            ->getServiceManager()->get('Config');
                        $basePath = $config['file_store']['local']['base_path']
                            ?: (OMEKA_PATH . '/files');
                        $storageId = $media->storageId();
                        foreach (['.tif', '.jp2'] as $tExt) {
                            $candidate = $basePath . '/' . $tileDir . '/' . $storageId . $tExt;
                            if (file_exists($candidate)) {
                                $tiledSource = $candidate;
                                break;
                            }
                        }
                        if ($tiledSource) {
                            $transform['source']['filepath'] = $tiledSource;
                            // Tiled sources are created by vips: no EXIF
                            // rotation, dimensions are already correct.
                            $transform['source']['skip_autorot'] = true;
                        }
                    }
                    // The processing of the original is limited whatever the
                    // imager, but not the one of a tiled source with vips.
                    if (!$tiledSource && $this->isTooLargeForDynamicProcessing($media)) {
                        return $this->errorResponse(
                            $this->tileMediaInfo($media)
                                ? new PsrMessage(
                                    'The image is too large to be processed dynamically: only tiles and derivatives are available.' // @translate
                                )
                                : new PsrMessage(
                                    'The Image server encountered an unexpected error that prevented it from fulfilling the request: the file is not tiled for dynamic processing.' // @translate
                                ),
                            \Laminas\Http\Response::STATUS_CODE_500
                        );
                    }
                    $imagePath = $this->imageServer()->transform($transform);
                }
            }
        }

        // Tiles are immutable, so cache one day/one week.
        $headers
            ->addHeaderLine('Cache-Control', 'public, max-age=86400, s-maxage=604800');

        // Redirect to the url when an existing file is available.
        if ($imageUrl) {
            // Header for CORS, required for access of IIIF.
            if ($this->settings()->get('iiifserver_append_cors_headers')) {
                $headers
                    ->addHeaderLine('Access-Control-Allow-Origin', '*');
            }
            $headers
                // Recommanded by feature "profileLinkHeader".
                ->addHeaderLine('Link', version_compare($this->requestedApiVersion, '3', '<')
                    ? '<http://iiif.io/api/image/2/level2.json>;rel="profile"'
                    : '<http://iiif.io/api/image/3/>;rel="profile"'
                )
                ->addHeaderLine('Content-Type', $transform['format']['feature']);

            // Redirect (302/307) to the url of the file.
            // TODO This is a local file (normal server, except iiip server): use 200.
            return $this->redirect()->toUrl($imageUrl);
        }

        // This is a transformed file.
        elseif ($imagePath) {
            $filesize = filesize($imagePath);
            if (empty($filesize)) {
                @unlink($imagePath);
                return $this->errorResponse(new PsrMessage(
                    'The Image server encountered an unexpected error that prevented it from fulfilling the request: the resulting file is not found or empty.' // @translate
                ), \Laminas\Http\Response::STATUS_CODE_500);
            }

            // Header for CORS, required for access of IIIF.
            if ($this->settings()->get('iiifserver_append_cors_headers')) {
                $headers
                    ->addHeaderLine('Access-Control-Allow-Origin', '*');
            }
            $headers
                // Recommanded by feature "profileLinkHeader".
                ->addHeaderLine('Link', version_compare($this->requestedApiVersion, '3', '<')
                    ? '<http://iiif.io/api/image/2/level2.json>;rel="profile"'
                    : '<http://iiif.io/api/image/3/>;rel="profile"'
                )
                ->addHeaderLine('Content-Type', $transform['format']['feature']);

            $headers
                ->addHeaderLine('Accept-Ranges: bytes');

            // TODO Check for Apache XSendFile or Nginx: https://stackoverflow.com/questions/4022260/how-to-detect-x-accel-redirect-nginx-x-sendfile-apache-support-in-php
            // TODO Use Laminas stream response?
            // $response = new \Laminas\Http\Response\Stream();

            // Adapted from https://stackoverflow.com/questions/15797762/reading-mp4-files-with-php.
            $hasRange = !empty($_SERVER['HTTP_RANGE']);
            if ($hasRange) {
                // Start/End are pointers that are 0-based.
                $start = 0;
                $end = $filesize - 1;
                $matches = [];
                $result = preg_match('/bytes=\h*(?<start>\d+)-(?<end>\d*)[\D.*]?/i', $_SERVER['HTTP_RANGE'], $matches);
                if ($result) {
                    $start = (int) $matches['start'];
                    if (!empty($matches['end'])) {
                        $end = (int) $matches['end'];
                    }
                }
                // Check valid range to avoid hack.
                $hasRange = $start >= 0 && $start <= $end && $end < $filesize;
            }

            if ($hasRange) {
                // Set partial content.
                $response
                    ->setStatusCode($response::STATUS_CODE_206);
                $headers
                    ->addHeaderLine('Content-Length: ' . ($end - $start + 1))
                    ->addHeaderLine("Content-Range: bytes $start-$end/$filesize");
            } else {
                $headers
                    ->addHeaderLine('Content-Length: ' . $filesize);
            }

            // Fix deprecated warning in \Laminas\Http\PhpEnvironment\Response::sendHeaders() (l. 113).
            $errorReporting = error_reporting();
            error_reporting($errorReporting & ~E_DEPRECATED);

            // Send headers separately to handle large files.
            $response->sendHeaders();

            error_reporting($errorReporting);

            // Clears all active output buffers to avoid memory overflow.
            $response->setContent('');
            while (ob_get_level()) {
                ob_end_clean();
            }

            if ($hasRange) {
                $fp = @fopen($imagePath, 'rb');
                $buffer = 1024 * 8;
                $pointer = $start;
                fseek($fp, $start, SEEK_SET);
                while (!feof($fp)
                    && $pointer <= $end
                    && connection_status() === CONNECTION_NORMAL
                ) {
                    set_time_limit(0);
                    echo fread($fp, min($buffer, $end - $pointer + 1));
                    flush();
                    $pointer += $buffer;
                }
                fclose($fp);
            } else {
                readfile($imagePath);
            }

            // TODO Fix issue with session. See readme of module XmlViewer.
            ini_set('display_errors', '0');

            @unlink($imagePath);

            // Return response to avoid default view rendering and to manage events.
            return $response;
        }

        // No result.
        else {
            return $this->errorResponse(new PsrMessage(
                'The Image server encountered an unexpected error that prevented it from fulfilling the request: the resulting file is empty or not found.' // @translate
            ), \Laminas\Http\Response::STATUS_CODE_500);
        }
    }

    /**
     * Check, clean and optimize the request for quicker transformation.
     *
     * @todo Move the maximum of checks in the Image Server.
     * @todo Use the result to build the canonical link for the header.
     *
     * @param MediaRepresentation $media
     * @return array|null Array of cleaned requested image, else null.
     */
    protected function cleanRequest(AbstractResourceEntityRepresentation $media): ?array
    {
        $transform = [];

        $transform['version'] = $this->requestedApiVersion;

        $transform['source']['type'] = 'original';
        if ($this->pdfPageSource) {
            $transform['source']['filepath'] = $this->pdfPageSource['filepath'];
            $transform['source']['media_type'] = 'image/jpeg';
            $transform['source']['skip_autorot'] = true;
            $sourceWidth = $this->pdfPageSource['width'];
            $sourceHeight = $this->pdfPageSource['height'];
        } else {
            $transform['source']['filepath'] = $this->getImagePath($media, 'original');
            $transform['source']['media_type'] = $media->mediaType();
            $imageSize = $this->imageSize($media, 'original');
            $sourceWidth = $imageSize['width'];
            $sourceHeight = $imageSize['height'];
        }
        $transform['source']['width'] = $sourceWidth;
        $transform['source']['height'] = $sourceHeight;

        // The regex in the route implies that all requests are valid (no 501),
        // but may be bad formatted (400).

        $region = $this->params('region');
        $size = $this->params('size');
        $rotation = $this->params('rotation');
        $quality = $this->params('quality');
        $format = $this->params('format');

        // Determine the region.
        // The region is simplified into "regionByPx" or "full" in all cases.

        // Full image.
        // Manage the case where the source and requested images are square too.
        // TODO Square is not supported by 2.0, only by 2.1, but the iiif validator bypasses it.
        if ($region == 'full' || ($region === 'square' && $sourceWidth === $sourceHeight)) {
            $transform['region'] = [
                'feature' => 'full',
                'x' => 0,
                'y' => 0,
                'width' => $sourceWidth,
                'height' => $sourceHeight,
            ];
        }

        // Square image.
        elseif ($region == 'square') {
            if ($sourceWidth > $sourceHeight) {
                $transform['region'] = [
                    'feature' => 'regionByPx',
                    'x' => (int) (($sourceWidth - $sourceHeight) / 2),
                    'y' => 0,
                    'width' => $sourceHeight,
                    'height' => $sourceHeight,
                ];
            } else {
                $transform['region'] = [
                    'feature' => 'regionByPx',
                    'x' => 0,
                    'y' => (int) (($sourceHeight - $sourceWidth) / 2),
                    'width' => $sourceWidth,
                    'height' => $sourceWidth,
                ];
            }
        }

        // "pct:x,y,w,h": regionByPct
        elseif (strpos($region, 'pct:') === 0) {
            $regionValues = explode(',', substr($region, 4));
            if (count($regionValues) !== 4) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the region "{region}" is incorrect.', // @translate
                    ['region' => $region]
                ))->setTranslator($this->translator()));
                return null;
            }
            $regionValues = array_map('floatval', $regionValues);
            // A quick check to avoid a possible transformation.
            if ($regionValues[0] == 0
                && $regionValues[1] == 0
                && $regionValues[2] == 100
                && $regionValues[3] == 100
            ) {
                $transform['region'] = [
                    'feature' => 'full',
                    'x' => 0,
                    'y' => 0,
                    'width' => $sourceWidth,
                    'height' => $sourceHeight,
                ];
            }
            // Normal region.
            else {
                $regionX = $regionValues[0];
                $regionY = $regionValues[1];
                $regionWidth = $regionValues[2];
                $regionHeight = $regionValues[3];
                $x = $sourceWidth * $regionX / 100;
                $y = $sourceHeight * $regionY / 100;
                // Don't return x or y greater than source.
                if ($x > $sourceWidth || $y > $sourceHeight) {
                    $this->_view->setVariable('message', (new PsrMessage(
                        'The Image server cannot fulfill the request: the region "{region}" is  outside the source.', // @translate
                        ['region' => $region]
                    ))->setTranslator($this->translator()));
                    return null;
                }
                $width = ($regionX + $regionWidth) <= 100
                    ? $sourceWidth * $regionWidth / 100
                    : $sourceWidth - $x;
                $height = ($regionY + $regionHeight) <= 100
                    ? $sourceHeight * $regionHeight / 100
                    : $sourceHeight - $y;
                $transform['region'] = [
                    'feature' => 'regionByPx',
                    'x' => (int) $x,
                    'y' => (int) $y,
                    'width' => (int) $width,
                    'height' => (int) $height,
                ];
                if ($transform['region']['x'] === 0
                    && $transform['region']['y'] === 0
                    && $transform['region']['width'] === $sourceWidth
                    && $transform['region']['height'] === $sourceHeight
                ) {
                    $transform['region']['feature'] = 'full';
                }
            }
        }

        // "x,y,w,h": regionByPx.
        else {
            $regionValues = explode(',', $region);
            if (count($regionValues) != 4) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the region "{region}" is incorrect.', // @translate
                    ['region' => $region]
                ))->setTranslator($this->translator()));
                return null;
            }
            $regionValues = array_map('intval', $regionValues);
            // A quick check to avoid a possible transformation.
            if ($regionValues[0] == 0
                && $regionValues[1] == 0
                && $regionValues[2] == $sourceWidth
                && $regionValues[3] == $sourceHeight
            ) {
                $transform['region'] = [
                    'feature' => 'full',
                    'x' => 0,
                    'y' => 0,
                    'width' => $sourceWidth,
                    'height' => $sourceHeight,
                ];
            }
            // Normal region.
            else {
                // Don't return x or y greater than source.
                $regionX = $regionValues[0];
                $regionY = $regionValues[1];
                if ($regionX > $sourceWidth || $regionY > $sourceHeight) {
                    $this->_view->setVariable('message', (new PsrMessage(
                        'The Image server cannot fulfill the request: the region "{region}" is  outside the source.', // @translate
                        ['region' => $region]
                    ))->setTranslator($this->translator()));
                    return null;
                }
                $regionWidth = $regionValues[2];
                $regionHeight = $regionValues[3];
                $x = $regionX;
                $y = $regionY;
                $width = ($x + $regionWidth) <= $sourceWidth
                    ? $regionWidth
                    : $sourceWidth - $x;
                $height = ($y + $regionHeight) <= $sourceHeight
                    ? $regionHeight
                    : $sourceHeight - $y;
                $transform['region'] = [
                    'feature' => 'regionByPx',
                    'x' => (int) $x,
                    'y' => (int) $y,
                    'width' => (int) $width,
                    'height' => (int) $height,
                ];
                if ($transform['region']['x'] === 0
                    && $transform['region']['y'] === 0
                    && $transform['region']['width'] === $sourceWidth
                    && $transform['region']['height'] === $sourceHeight
                ) {
                    $transform['region']['feature'] = 'full';
                }
            }
        }

        // Check sizes to avoid a possible issue.
        if ($transform['region']['x'] < 0
            || $transform['region']['y'] < 0
            || $transform['region']['width'] <= 0
            || $transform['region']['height'] <= 0
        ) {
            $this->_view->setVariable('message', (new PsrMessage(
                'The Image server cannot fulfill the request: the region "{region}" is invalid.', // @translate
                ['region' => $region]
            ))->setTranslator($this->translator()));
            return null;
        }

        // Determine the size.
        // The width and height are set in all cases, so it is useless to check
        // the feature in most of the case.
        // TODO Clarify feature names (even if useless now since width and height are always determined early).
        // TODO Manage upscaling via a parameter in config.

        // Manage the main difference between version 2 and 3.
        $upscale = mb_substr($size, 0, 1) === '^';
        $versionIsGreaterOrEqual3 = version_compare($this->requestedApiVersion, '3', '>=');
        if ($upscale && !$versionIsGreaterOrEqual3) {
            $this->_view->setVariable('message', (new PsrMessage(
                'The Image server cannot fulfill the request: the size "{size}" is incorrect for API version {version}.', // @translate
                ['size' => $size, 'version' => $this->requestedApiVersion]
            ))->setTranslator($this->translator()));
            return null;
        }

        // Full image.
        elseif ($size === 'full') {
            // This value is not allowed in version 3.
            if ($versionIsGreaterOrEqual3) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the size "{size}" is incorrect.', // @translate
                    ['size' => $size]
                ))->setTranslator($this->translator()));
                return null;
            }
            $transform['size'] = [
                'feature' => 'max',
                'upscale' => $upscale,
                'width' => $transform['region']['width'],
                'height' => $transform['region']['height'],
            ];
        }

        // Max image (but below the max of the server).
        elseif ($size === 'max') {
            $transform['size'] = [
                'feature' => 'max',
                'upscale' => $upscale,
                'width' => $transform['region']['width'],
                'height' => $transform['region']['height'],
            ];
        }

        // TODO Currently, the module doesn't set any max size, so max is full.
        elseif ($size === '^max') {
            $transform['size'] = [
                'feature' => 'max',
                'upscale' => $upscale,
                'width' => $transform['region']['width'],
                'height' => $transform['region']['height'],
            ];
        }

        // "pct:x": sizeByPct
        elseif (strpos($size, 'pct:') === 0 || strpos($size, '^pct:') === 0) {
            $sizePercentage = floatval(substr($size, $upscale ? 5 : 4));
            if (empty($sizePercentage)) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the size "{size}" is incorrect.', // @translate
                    ['size' => $size]
                ))->setTranslator($this->translator()));
                return null;
            }
            // A quick check to avoid a possible transformation.
            if ($sizePercentage == 100) {
                // TODO Manage upscaling.
                $transform['size'] = [
                    'feature' => 'max',
                    'upscale' => $upscale,
                    'width' => $transform['region']['width'],
                    'height' => $transform['region']['height'],
                ];
            }
            // Normal size.
            else {
                $transform['size'] = [
                    'feature' => 'sizeByWh',
                    'upscale' => $upscale,
                    'width' => (int) ($transform['region']['width'] * $sizePercentage / 100),
                    'height' => (int) ($transform['region']['height'] * $sizePercentage / 100),
                ];
                // TODO Manage max upscale.
            }
        }

        // "!w,h": sizeByConfinedWh (keep ratio), with or without upscale.
        elseif (strpos($size, '!') === 0 || strpos($size, '^!') === 0) {
            $pos = strpos($size, ',');
            $start = $upscale ? 2 : 1;
            $destinationWidth = (int) substr($size, $start, $pos - $start);
            $destinationHeight = (int) substr($size, $pos + 1);
            if (empty($destinationWidth) || empty($destinationHeight)) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the size "{size}" is incorrect.', // @translate
                    ['size' => $size]
                ))->setTranslator($this->translator()));
                return null;
            }

            // A quick check to avoid a possible transformation.
            // Without upscaling, any bounding box >= region means
            // the full region fits: use max. With upscaling, require
            // at least one dimension to match exactly (otherwise the
            // upscaled best-fit would be larger than the region).
            if ($destinationWidth >= $transform['region']['width']
                && $destinationHeight >= $transform['region']['height']
                && (!$upscale
                    || $destinationWidth == $transform['region']['width']
                    || $destinationHeight == $transform['region']['height']
                )
            ) {
                $transform['size'] = [
                    'feature' => 'max',
                    'upscale' => $upscale,
                    'width' => $transform['region']['width'],
                    'height' => $transform['region']['height'],
                ];
            } else {
                $pctWidth = $destinationWidth / $transform['region']['width'];
                $pctHeight = $destinationHeight / $transform['region']['height'];
                if ($pctWidth > $pctHeight) {
                    $transform['size'] = [
                        'feature' => 'sizeByConfinedWh',
                        'upscale' => $upscale,
                        'width' => (int) ($transform['region']['width'] * $pctHeight),
                        'height' => $destinationHeight,
                    ];
                } elseif ($pctWidth < $pctHeight) {
                    $transform['size'] = [
                        'feature' => 'sizeByConfinedWh',
                        'upscale' => $upscale,
                        'width' => $destinationWidth,
                        'height' => (int) ($transform['region']['height'] * $pctWidth),
                    ];
                } else {
                    $transform['size'] = [
                        'feature' => 'sizeByConfinedWh',
                        'upscale' => $upscale,
                        'width' => $destinationWidth,
                        'height' => $destinationHeight,
                    ];
                }
            }
        }

        // "w,h" (no ratio check), "w," or ",h" (keep ratio) with upscale or not.
        else {
            $pos = strpos($size, ',');
            $start = $upscale ? 1 : 0;
            $destinationWidth = (int) substr($size, $start, $pos - $start);
            $destinationHeight = (int) substr($size, $pos + 1);
            if (empty($destinationWidth) && empty($destinationHeight)) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the size "{size}" is incorrect.', // @translate
                    ['size' => $size]
                ))->setTranslator($this->translator()));
                return null;
            }

            // "w,h": sizeByWhListed or sizeByForcedWh (no ratio check).
            if ($destinationWidth && $destinationHeight) {
                // Check the size only if the region is full, else it's forced.
                if ($transform['region']['feature'] == 'full') {
                    $availableTypes = ['square', 'medium', 'large', 'original'];
                    foreach ($availableTypes as $imageType) {
                        $filepath = $this->getImagePath($media, $imageType);
                        if ($filepath) {
                            $imageSize = $this->imageSize($media, $imageType);
                            if ($destinationWidth == $imageSize['width'] && $destinationHeight == $imageSize['height']) {
                                $transform['size']['feature'] = 'max';
                                $transform['size']['upscale'] = $upscale;
                                $transform['size']['width'] = $destinationWidth;
                                $transform['size']['height'] = $destinationHeight;
                                // Change the source file to avoid a transformation.
                                // TODO Check the format?
                                if ($imageType != 'original') {
                                    $transform['source']['type'] = $imageType;
                                    $transform['source']['filepath'] = $filepath;
                                    $transform['source']['media_type'] = 'image/jpeg';
                                    $transform['source']['width'] = $imageSize['width'];
                                    $transform['source']['height'] = $imageSize['height'];
                                    $transform['region']['x'] = 0;
                                    $transform['region']['y'] = 0;
                                    $transform['region']['width'] = $imageSize['width'];
                                    $transform['region']['height'] = $imageSize['height'];
                                }
                                break;
                            }
                        }
                    }
                }
                if (empty($transform['size']['feature'])) {
                    $transform['size'] = [
                        'feature' => 'sizeByForcedWh',
                        'upscale' => $upscale,
                        'width' => $destinationWidth,
                        'height' => $destinationHeight,
                    ];
                }
            }

            // "w,": sizeByW (keep ratio).
            elseif ($destinationWidth && empty($destinationHeight)) {
                $pctWidth = $destinationWidth / $transform['region']['width'];
                $transform['size'] = [
                    'feature' => 'sizeByW',
                    'upscale' => $upscale,
                    'width' => $destinationWidth,
                    'height' => max(1, (int) round($transform['region']['height'] * $pctWidth)),
                ];
            }

            // ",h": sizeByH (keep ratio).
            elseif (empty($destinationWidth) && $destinationHeight) {
                $pctHeight = $destinationHeight / $transform['region']['height'];
                $transform['size'] = [
                    'feature' => 'sizeByH',
                    'upscale' => $upscale,
                    'width' => max(1, (int) round($transform['region']['width'] * $pctHeight)),
                    'height' => $destinationHeight,
                ];
            }

            // Not supported.
            else {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the size "{size}" is not supported.', // @translate
                    ['size' => $size]
                ))->setTranslator($this->translator()));
                return null;
            }
        }

        // Check sizes to avoid a possible issue.
        if ($transform['size']['width'] <= 0
            || $transform['size']['height'] <= 0
        ) {
            $this->_view->setVariable('message', (new PsrMessage(
                'The Image server cannot fulfill the request: the size "{size}" is invalid.', // @translate
                ['size' => $size]
            ))->setTranslator($this->translator()));
            return null;
        }

        // Check strict upscale of api v3.
        if (!$upscale && $versionIsGreaterOrEqual3
            && ($transform['size']['width'] > $transform['region']['width'] || $transform['size']['height'] > $transform['region']['height'])
        ) {
            $this->_view->setVariable('message', (new PsrMessage(
                'The Image server cannot fulfill the request: the region "{region}" or size "{size}" is incorrect for api version {version}.', // @translate
                ['region' => $region, 'size' => $size, 'version' => $this->requestedApiVersion]
            ))->setTranslator($this->translator()));
            return null;
        }

        // Determine the mirroring and the rotation.

        $transform['mirror']['feature'] = substr($rotation, 0, 1) === '!' ? 'mirror' : 'default';
        if ($transform['mirror']['feature'] != 'default') {
            $rotation = substr($rotation, 1);
        }

        // Strip leading and ending zeros.
        if (strpos($rotation, '.') === false) {
            $rotation += 0;
        }
        // This may be a float, so keep all digits, because they can be managed
        // by the image server.
        else {
            $rotation = trim($rotation, '0');
            $rotationDotPos = strpos($rotation, '.');
            if ($rotationDotPos === strlen($rotation) - 1) {
                $rotation = (int) trim($rotation, '.');
            } elseif ($rotationDotPos === 0) {
                $rotation = '0' . $rotation;
            }
        }

        // No rotation.
        if (empty($rotation)) {
            $transform['rotation']['feature'] = 'noRotation';
        }

        // Simple rotation.
        elseif ($rotation == 90 || $rotation == 180 || $rotation == 270) {
            $transform['rotation']['feature'] = 'rotationBy90s';
            $transform['rotation']['degrees'] = $rotation;
        }

        // Arbitrary rotation.
        else {
            $transform['rotation']['feature'] = 'rotationArbitrary';
            $transform['rotation']['degrees'] = $rotation;
        }

        // Determine the quality.
        // The regex in route checks it.
        $transform['quality']['feature'] = $quality;

        // Determine the format. The regex in route checks it first.
        // @see https://www.php.net/manual/fr/function.imagetypes.php
        if (!isset($this->mediaTypes[$format])) {
            /** @var \ImageServer\ImageServer\AbstractImager $imager */
            $imager = $this->imageServer()->getImager();
            if (!$imager->checkExtension($format)) {
                $this->_view->setVariable('message', (new PsrMessage(
                    'The Image server cannot fulfill the request: the format "{format}" is not supported.', // @translate
                    ['format' => $format]
                ))->setTranslator($this->translator()));
                return null;
            }
            $transform['format']['feature'] = $imager->getMediaTypeFromExtension($format);
            return $transform;
        }

        $transform['format']['feature'] = $this->mediaTypes[$format] ?? $format;
        return $transform;
    }

    /**
     * Get a pre tiled image from Omeka derivatives.
     *
     * Omeka derivative are light and basic pretiled files, that can be used for
     * a request of a full region as a fullsize.
     * @todo To be improved. Currently, thumbnails are used only with exact sizes.
     *
     * @param MediaRepresentation $file
     * @param array $transform
     * @return array|null Associative array with the file path, the derivative
     * type, the width and the height. Null if none.
     */
    protected function useOmekaDerivative(AbstractResourceEntityRepresentation $media, array $transform): ?array
    {
        // Some requirements to get tiles.
        if ($transform['region']['feature'] != 'full') {
            return null;
        }

        // Check size. Here, the "full" is already checked.
        $useDerivativePath = false;

        // Currently, the check is not done on square and original sizes.
        $availableTypes = ['medium', 'large'];
        foreach ($availableTypes as $derivativeType) {
            $imageSize = $this->imageSize($media, $derivativeType);
            $derivativeWidth = $imageSize['width'];
            $derivativeHeight = $imageSize['height'];
            switch ($transform['size']['feature']) {
                case 'sizeByW':
                case 'sizeByH':
                    $constraint = $transform['size']['feature'] == 'sizeByW'
                        ? $transform['size']['width']
                        : $transform['size']['height'];

                    // Check if width is lower than fulllsize or thumbnail.
                    // Omeka and IIIF doesn't use the same type of constraint, so
                    // a double check is done.
                    // TODO To be improved.
                    if ($constraint <= $derivativeWidth || $constraint <= $derivativeHeight) {
                        $useDerivativePath = true;
                        break 2;
                    }
                    break;

                case 'sizeByWh':
                case 'sizeByConfinedWh':
                case 'sizeByWhListed':
                case 'sizeByForcedWh':
                    $constraintW = $transform['size']['width'];
                    $constraintH = $transform['size']['height'];

                    // Check if width is lower than fulllsize or thumbnail.
                    if ($constraintW <= $derivativeWidth || $constraintH <= $derivativeHeight) {
                        $useDerivativePath = true;
                        break 2;
                    }
                    break;

                case 'sizeByPct':
                    // TODO Check the height too? Anyway, it requires to update the percent in $transform (percent x source width / derivative width).
                    if ($transform['size']['percentage'] <= ($derivativeWidth * 100 / $transform['source']['width'])) {
                        // $useDerivativePath = true;
                    }
                    break;

                case 'full':
                case 'max':
                    // The derivative type is already checked in the previous step,
                    // so source and region contain already the derivative file path
                    // and size.
                    if ($derivativeType === $transform['source']['type']) {
                        $useDerivativePath = true;
                        break 2;
                    }
                    break;

                default:
                    break;
            }
        }

        if ($useDerivativePath) {
            $derivativePath = $this->getImagePath($media, $derivativeType);

            return [
                'filepath' => $derivativePath,
                'derivativeType' => $derivativeType,
                'media_type' => 'image/jpeg',
                'width' => $derivativeWidth,
                'height' => $derivativeHeight,
            ];
        }

        return null;
    }

    /**
     * Get a pre tiled image.
     *
     * @todo Prebuild tiles directly with the IIIF standard (same type of url).
     *
     * @param MediaRepresentation $media
     * @param array $transform
     * @return array|null Associative array with the file path, the derivative
     * type, the width and the height. Null if none.
     */
    protected function usePreTiled(AbstractResourceEntityRepresentation $media, array $transform): ?array
    {
        $tileInfo = $this->tileMediaInfo($media);
        return $tileInfo
            ? $this->tileServer($tileInfo, $transform)
            : null;
    }

    /**
     * Check if the image is bigger than the max size for dynamic processing.
     *
     * The size is the number of pixels, that determines the memory used.
     */
    protected function isTooLargeForDynamicProcessing(AbstractResourceEntityRepresentation $media): bool
    {
        $maxSize = (int) $this->settings()->get('imageserver_image_max_size');
        if (!$maxSize) {
            return false;
        }
        $dimensions = $media->mediaData()['dimensions']['original'] ?? [];
        $width = (int) ($dimensions['width'] ?? 0);
        $height = (int) ($dimensions['height'] ?? 0);
        if (!$width || !$height) {
            // Only a local file is checked, without download.
            $filepath = $this->mediaPath($media);
            $size = is_file($filepath) ? @getimagesize($filepath) : false;
            [$width, $height] = $size ? [(int) $size[0], (int) $size[1]] : [0, 0];
        }
        return $width * $height > $maxSize;
    }

    /**
     * Aggregate the requested zone of the image in the module Analytics.
     */
    protected function recordAnalyticsSegment(AbstractResourceEntityRepresentation $media, array $transform): void
    {
        if (($transform['region']['feature'] ?? null) !== 'regionByPx') {
            return;
        }
        $services = $this->getEvent()->getApplication()->getServiceManager();
        if (!$services->has('Analytics\SegmentRecorder')) {
            return;
        }
        /** @var \Analytics\Stdlib\SegmentRecorder $recorder */
        $recorder = $services->get('Analytics\SegmentRecorder');
        if (!$recorder->isEnabled()) {
            return;
        }
        $cells = (new \Analytics\Stdlib\SegmentBucketer())->regionCells(
            (int) $transform['region']['x'],
            (int) $transform['region']['y'],
            (int) $transform['region']['width'],
            (int) $transform['region']['height'],
            (int) $transform['source']['width'],
            (int) $transform['source']['height']
        );
        $recorder->record($media->resourceName(), (int) $media->id(), \Analytics\Stdlib\SegmentRecorder::TYPE_REGION, $cells);
    }

    /**
     * Check if the imager used for a transformation is vips.
     *
     * The imager is checked, not the setting, because an imager that is not
     * available falls back to Auto.
     */
    protected function isVipsImager(array $transform): bool
    {
        $imager = $this->imageServer()->getImager();
        if ($imager instanceof \ImageServer\ImageServer\Auto) {
            $imager = $imager->getImager($transform);
        }
        return $imager instanceof \ImageServer\ImageServer\Vips
            || $imager instanceof \ImageServer\ImageServer\PhpVips;
    }

    protected function mediaPath(AbstractResourceEntityRepresentation $media, string $imageType = 'original'): string
    {
        $storagePath = $imageType == 'original'
            ? $this->getStoragePath($imageType, $media->filename())
            : $this->getStoragePath($imageType, $media->storageId(), 'jpg');
        $filepath = $this->basePath . DIRECTORY_SEPARATOR . $storagePath;
        if (file_exists($filepath) && is_readable($filepath)) {
            return $filepath;
        }
        return $imageType == 'original'
            ? $media->originalUrl()
            : $media->thumbnailUrl($imageType);
    }

    /**
     * Get path to an original or derivative file for an image. May be a url.
     *
     * @param MediaRepresentation $media
     * @param string $imageType
     * @return string|null Null if not exists.
     */
    protected function getImagePath(AbstractResourceEntityRepresentation $media, string $imageType = 'original'): ?string
    {
        return strpos($media->mediaType(), 'image/') === 0
            ? $this->mediaPath($media, $imageType)
            : null;
    }
}
