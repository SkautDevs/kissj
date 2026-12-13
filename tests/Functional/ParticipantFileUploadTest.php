<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\FileHandler\SaveFileHandler;
use kissj\Participant\Participant;
use LogicException;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Psr7\UploadedFile;
use Tests\AppTestCase;

class ParticipantFileUploadTest extends AppTestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    /** @var list<string> */
    private array $storedFilenames = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            @unlink($path);
        }
        $this->temporaryPaths = [];

        parent::tearDown();
    }

    public function testValidPdfIsStoredAndOnlyTheSuccessMessageIsShown(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoggedOpenIst($app);

        try {
            $pdf = $this->upload('%PDF-1.4', 'consent.pdf', 'application/pdf');
            $shown = $this->submitDetails($app, $participant, $pdf);

            self::assertSame([$this->success($app)], $shown);
            $fresh = $this->getFreshParticipant($app, $participant);
            self::assertSame('first note', $fresh->notes);
            $storedFilename = $fresh->getUploadedFilename('parentalConsent');
            self::assertNotNull($storedFilename);
            $this->storedFilenames[] = $storedFilename;
        } finally {
            $this->removeStoredFiles($app);
        }
    }

    public function testFileOverTenMegabytesIsRefusedWithNoticeAndTextFieldsAreSaved(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoggedOpenIst($app);
        $tooBig = $this->upload('%PDF-1.4', 'big.pdf', 'application/pdf', 10_000_001);

        $shown = $this->submitDetails($app, $participant, $tooBig);

        self::assertSame(
            [$this->translate($app, 'flash.warning.fileTooBig', ['%name%' => 'big.pdf']), $this->success($app)],
            $shown,
        );
        $this->assertSavedWithoutFile($app, $participant);
    }

    public function testWrongContentTypeIsRefusedWithNoticeAndTextFieldsAreSaved(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoggedOpenIst($app);
        $script = $this->upload('MZ', 'virus.exe', 'application/x-msdownload');

        $shown = $this->submitDetails($app, $participant, $script);

        self::assertSame(
            [$this->translate($app, 'flash.warning.invalidFileType', ['%name%' => 'virus.exe']), $this->success($app)],
            $shown,
        );
        $this->assertSavedWithoutFile($app, $participant);
    }

    public function testNoFileChosenSavesTheFieldsAndShowsOnlyTheSuccessMessage(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoggedOpenIst($app);
        $noFile = $this->upload('', '', '', 0, UPLOAD_ERR_NO_FILE);

        $shown = $this->submitDetails($app, $participant, $noFile);

        self::assertSame([$this->success($app)], $shown);
        $this->assertSavedWithoutFile($app, $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<string>
     */
    private function submitDetails(App $app, Participant $participant, UploadedFile $file): array
    {
        $event = $participant->getUserButNotNull()->event;
        $request = $this->createRequest($this->urlFor($app, 'changeDetails', $event), 'POST', ['notes' => 'first note'])
            ->withUploadedFiles(['parentalConsent' => $file]);

        $followed = $this->requestFollowingRedirects($request);

        self::assertSame(200, $followed->response->getStatusCode(), implode(' -> ', $followed->paths));

        return array_column($followed->shownMessages, 'message');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertSavedWithoutFile(App $app, Participant $participant): void
    {
        $fresh = $this->getFreshParticipant($app, $participant);
        self::assertSame('first note', $fresh->notes);
        self::assertNull($fresh->getUploadedFilename('parentalConsent'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function success(App $app): string
    {
        return $this->translate($app, 'flash.success.detailsSaved');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLoggedOpenIst(App $app): Participant
    {
        $participant = $this->createParticipantWithRole(
            $app->getContainer(),
            'ist',
            $this->getObrokTestEvent($app),
        );
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];

        return $participant;
    }

    private function upload(
        string $bytes,
        string $clientName,
        string $clientType,
        ?int $declaredSize = null,
        int $error = UPLOAD_ERR_OK,
    ): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'participant-file-upload');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new LogicException('Cannot write the upload fixture');
        }
        $this->temporaryPaths[] = $path;

        return new UploadedFile($path, $clientName, $clientType, $declaredSize ?? strlen($bytes), $error);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function removeStoredFiles(App $app): void
    {
        $fileHandler = $this->getService($app, SaveFileHandler::class);
        foreach ($this->storedFilenames as $filename) {
            $fileHandler->deleteFile($filename);
        }
        $this->storedFilenames = [];
    }
}
