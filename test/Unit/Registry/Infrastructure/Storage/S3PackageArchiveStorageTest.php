<?php

declare(strict_types=1);

namespace PackioTest\Unit\Registry\Infrastructure\Storage;

use const DATE_ATOM;

use Aws\Api\DateTimeResult;
use Aws\Result;
use Aws\S3\S3ClientInterface;
use Packio\Registry\Application\Storage\ArchiveObjectMetadata;
use Packio\Registry\Infrastructure\Storage\S3PackageArchiveStorage;
use PackioTest\Support\Base\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use RuntimeException;

use function fclose;
use function fopen;
use function fwrite;
use function iterator_to_array;
use function rewind;

#[AllowMockObjectsWithoutExpectations]
final class S3PackageArchiveStorageTest extends UnitTestCase
{
    public function testListsFileAgeFromLastModified(): void
    {
        $s3Client = $this->createStub(S3ClientInterface::class);
        $s3Client->method('__call')->willReturn(new Result([
            'Contents' => [
                [
                    'Key'          => 'private/org/a',
                    'Size'         => 1,
                    'LastModified' => new DateTimeResult('2026-06-10T12:00:00+00:00'),
                ],
                [
                    'Key'  => 'private/org/b',
                    'Size' => 1,
                ],
                [
                    'Key'          => 'private/org/c',
                    'Size'         => 1,
                    'LastModified' => 'garbage',
                ],
            ],
        ]));

        $objects = iterator_to_array(
            new S3PackageArchiveStorage($s3Client, 'packio-archives', 16_777_216)->list('private/org/'),
            false,
        );

        self::assertSame('2026-06-10T12:00:00+00:00', $objects[0]->lastModified?->format(DATE_ATOM));
        self::assertNull($objects[1]->lastModified);
        self::assertNull($objects[2]->lastModified);
    }

    public function testRejectsStreamUploadWithoutVerifiedMetadata(): void
    {
        $body = fopen('php://temp', 'rb+');
        self::assertIsResource($body);
        fwrite($body, 'archive-bytes');
        rewind($body);

        $s3PackageArchiveStorage = new S3PackageArchiveStorage(
            $this->createMock(S3ClientInterface::class),
            'packio-archives',
            16_777_216,
        );

        try {
            $this->expectException(RuntimeException::class);

            $s3PackageArchiveStorage->put('private/org/org-1/dist/acme/tools/1.0.0_ref.zip', $body, new ArchiveObjectMetadata());
        } finally {
            fclose($body);
        }
    }
}
