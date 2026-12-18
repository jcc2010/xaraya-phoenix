<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\SecondStep;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use RobThree\Auth\Providers\Qr\IQRCodeProvider;
use SensitiveParameter;

/** Draws QR codes here, as SVG: no other service sees the secret, and no image extension is needed. */
final class QrSvg implements IQRCodeProvider
{
    public function getQRCodeImage(#[SensitiveParameter] string $qrText, int $size): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => false,
            'eccLevel' => EccLevel::M,
            'drawLightModules' => false,
        ]);

        // One white rectangle instead of a path per light module; white in dark mode too, as scanners expect.
        return (string) preg_replace('/>/', '><rect width="100%" height="100%" fill="#fff"/>', (string) (new QRCode($options))->render($qrText), 1);
    }

    public function getMimeType(): string
    {
        return 'image/svg+xml';
    }
}
