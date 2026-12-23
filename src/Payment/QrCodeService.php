<?php

declare(strict_types=1);

namespace kissj\Payment;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelMedium;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\Result\ResultInterface;
use Endroid\QrCode\Writer\SvgWriter;
use Endroid\QrCode\Writer\WriterInterface;
use SensitiveParameter;

class QrCodeService
{
    public function generateQrBase64FromString(#[SensitiveParameter] string $getQrCodeString): string
    {
        return $this->build(new PngWriter(), [], $getQrCodeString)->getDataUri();
    }

    /** One <svg> element to put straight into a page */
    public function generateQrSvgFromString(#[SensitiveParameter] string $content): string
    {
        return $this->build(
            new SvgWriter(),
            [SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => true],
            $content,
        )->getString();
    }

    /**
     * @param array<string, mixed> $writerOptions
     */
    private function build(
        WriterInterface $writer,
        array $writerOptions,
        #[SensitiveParameter] string $content,
    ): ResultInterface {
        return Builder::create()
            ->writer($writer)
            ->writerOptions($writerOptions)
            ->data($content)
            ->encoding(new Encoding('UTF-8'))
            ->errorCorrectionLevel(new ErrorCorrectionLevelMedium())
            ->size(200)
            ->margin(20)
            ->roundBlockSizeMode(new RoundBlockSizeModeMargin())
            ->build();
    }
}
