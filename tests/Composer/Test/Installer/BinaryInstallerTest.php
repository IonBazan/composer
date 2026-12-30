<?php declare(strict_types=1);

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\Test\Installer;

use Composer\Installer\BinaryInstaller;
use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Util\Filesystem;
use Composer\Test\TestCase;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;

class BinaryInstallerTest extends TestCase
{
    /**
     * @var string
     */
    protected $rootDir;

    /**
     * @var string
     */
    protected $vendorDir;

    /**
     * @var string
     */
    protected $binDir;

    /**
     * @var \Composer\IO\IOInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $io;

    /**
     * @var Filesystem
     */
    protected $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem;

        $this->rootDir = self::getUniqueTmpDirectory();
        $this->vendorDir = $this->rootDir.DIRECTORY_SEPARATOR.'vendor';
        $this->ensureDirectoryExistsAndClear($this->vendorDir);

        $this->binDir = $this->rootDir.DIRECTORY_SEPARATOR.'bin';
        $this->ensureDirectoryExistsAndClear($this->binDir);

        $this->io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->fs->removeDirectory($this->rootDir);
    }

    /**
     * @dataProvider executableBinaryProvider
     */
    public function testInstallAndExecBinaryWithFullCompat(string $contents): void
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['binary']);

        $this->ensureDirectoryExistsAndClear($this->vendorDir.'/foo/bar');
        file_put_contents($this->vendorDir.'/foo/bar/binary', $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        $proc = new ProcessExecutor();
        $proc->execute($this->binDir.'/binary arg', $output);
        self::assertEquals('', $proc->getErrorOutput());
        self::assertEquals('success arg', $output);
    }

    /**
     * @dataProvider provideConflictingFiles
     */
    public function testConflictingBinaryOfAnotherPackageIsKept(string $contents): void
    {
        $good = $this->createPackageWithBinary('good/tool', 'tool', $contents);
        $other = $this->createPackageWithBinary('other/tool', 'tool', $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($good, $this->vendorDir.'/good/tool');
        $proxy = (string) file_get_contents($this->binDir.'/tool');
        $batProxy = (string) file_get_contents($this->binDir.'/tool.bat');

        $installer->installBinaries($other, $this->vendorDir.'/other/tool');
        $installer->removeBinaries($other, $this->vendorDir.'/other/tool');
        $installer->installBinaries($other, $this->vendorDir.'/other/tool');

        self::assertStringEqualsFile($this->binDir.'/tool', $proxy);
        self::assertStringEqualsFile($this->binDir.'/tool.bat', $batProxy);

        $installer->removeBinaries($good, $this->vendorDir.'/good/tool');
        self::assertFileDoesNotExist($this->binDir.'/tool');
        self::assertFileDoesNotExist($this->binDir.'/tool.bat');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideConflictingFiles(): array
    {
        return [
            'php' => ["#!/usr/bin/env php\n<?php echo 'foo';\n"],
            'shell' => ["#!/bin/sh\necho foo\n"],
        ];
    }

    /**
     * @dataProvider provideInstallPaths
     */
    public function testConflictingProjectFileIsKept(bool $withInstallPath): void
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/console', "#!/usr/bin/env php\n<?php echo 'foo';\n");
        file_put_contents($this->binDir.'/console', '<?php // project file');
        file_put_contents($this->binDir.'/console.bat', '@php console');

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->removeBinaries($package, $withInstallPath ? $this->vendorDir.'/foo/bar' : null);
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        self::assertStringEqualsFile($this->binDir.'/console', '<?php // project file');
        self::assertStringEqualsFile($this->binDir.'/console.bat', '@php console');
    }

    /**
     * @requires function symlink
     */
    public function testConflictingProjectSymlinkIsKept(): void
    {
        $package = $this->createPackageWithBinary('foo/bar', 'console', "#!/usr/bin/env php\n<?php echo 'foo';\n");
        file_put_contents($this->rootDir.'/console', '<?php // project file');
        if (!@symlink('../console', $this->binDir.'/console')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $installer = new BinaryInstaller($this->io, $this->binDir, 'auto', $this->fs);
        $installer->removeBinaries($package, $this->vendorDir.'/foo/bar');
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        self::assertTrue(is_link($this->binDir.'/console'));
        self::assertStringEqualsFile($this->rootDir.'/console', '<?php // project file');
    }

    /**
     * @dataProvider provideInstallPaths
     */
    public function testRemoveBinariesAfterPackageFilesAreGone(bool $withInstallPath): void
    {
        $php = $this->createPackageWithBinary('foo/php', "bin/it's php", "<?php echo 'foo';\n");
        $shell = $this->createPackageWithBinary('foo/50% shell', "bin/it's shell", "#!/bin/sh\necho foo\n");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($php, $this->vendorDir.'/foo/php');
        $installer->installBinaries($shell, $this->vendorDir.'/foo/50% shell');
        self::assertCount(4, (array) glob($this->binDir.'/*'));

        $this->fs->removeDirectory($this->vendorDir.'/foo');
        $installer->removeBinaries($php, $withInstallPath ? $this->vendorDir.'/foo/php' : null);
        $installer->removeBinaries($shell, $withInstallPath ? $this->vendorDir.'/foo/50% shell' : null);
        self::assertFileDoesNotExist($this->binDir);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideInstallPaths(): array
    {
        return [
            'with install path' => [true],
            'without install path' => [false],
        ];
    }

    public function testRemoveBinariesWithRelativeInstallPath(): void
    {
        $package = $this->createPackageWithBinary('foo/bar', 'binary', "<?php echo 'foo';\n");
        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);

        $cwd = (string) getcwd();
        chdir($this->rootDir);
        $installer->installBinaries($package, 'vendor/foo/bar/');
        $installed = file_exists($this->binDir.'/binary');
        $this->fs->removeDirectory($this->vendorDir.'/foo');
        $installer->removeBinaries($package, 'vendor/foo/bar/');
        chdir($cwd);

        self::assertTrue($installed);
        self::assertFileDoesNotExist($this->binDir);
    }

    /**
     * @dataProvider provideProxiesOfOtherVersions
     */
    public function testRemoveBinariesRecognizesProxiesOfOtherVersions(string $file, string $contents): void
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/tool', "<?php echo 'foo';\n");
        $other = $this->createPackageWithBinary('other/bar', 'bin/tool', "<?php echo 'foo';\n");
        file_put_contents($this->binDir.'/'.$file, $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->removeBinaries($other, $this->vendorDir.'/other/bar');
        self::assertStringEqualsFile($this->binDir.'/'.$file, $contents);

        $installer->removeBinaries($package, $this->vendorDir.'/foo/bar');
        self::assertFileDoesNotExist($this->binDir.'/'.$file);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideProxiesOfOtherVersions(): array
    {
        return [
            '1.0 shell' => ['tool', <<<'EOL'
#!/usr/bin/env sh

dir=$(d=${0%[/\\]*}; cd "$d"; cd '../vendor/foo/bar/bin' && pwd)

dir=$(echo $dir | sed 's/ /\ /g')
"${dir}/tool" "$@"

EOL
            ],
            '1.10 shell on Windows' => ['tool', <<<'EOL'
#!/usr/bin/env sh

dir=$(cd "${0%[/\\]*}" > /dev/null; cd "../vendor/foo/bar/bin" && pwd)

"${dir}/tool" "$@"

EOL
            ],
            '1.10 bat' => ['tool.bat', "@ECHO OFF\r\nsetlocal DISABLEDELAYEDEXPANSION\r\nSET BIN_TARGET=%~dp0/../vendor/foo/bar/bin/tool\r\nphp \"%BIN_TARGET%\" %*\r\n"],
            '2.0 php' => ['tool', <<<'EOL'
#!/usr/bin/env php
<?php

/**
 * Proxy PHP file generated by Composer
 *
 * This file includes the referenced bin path (../vendor/foo/bar/bin/tool) using eval to remove the shebang if present
 *
 * @generated
 */

$binPath = realpath(__DIR__ . "/" . '../vendor/foo/bar/bin/tool');

EOL
            ],
        ];
    }

    /**
     * @dataProvider provideInstallPaths
     * @requires function symlink
     */
    public function testRemoveBinariesRemovesBrokenSymlink(bool $withInstallPath): void
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/tool', "<?php echo 'foo';\n");
        if (!@symlink('../vendor/foo/bar/bin/tool', $this->binDir.'/tool')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }
        $this->fs->removeDirectory($this->vendorDir.'/foo');

        $installer = new BinaryInstaller($this->io, $this->binDir, 'auto', $this->fs);
        $installer->removeBinaries($package, $withInstallPath ? $this->vendorDir.'/foo/bar' : null);

        self::assertFalse(is_link($this->binDir.'/tool'));
    }

    /**
     * @requires function symlink
     */
    public function testInstallBinaryRejectsSymlinkEscapingPackageDir(): void
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['bin/pwn']);

        // A file outside the package install directory that must not be touched.
        $victim = $this->rootDir.'/victim.sh';
        file_put_contents($victim, "#!/bin/sh\necho pwned\n");
        chmod($victim, 0644);
        clearstatcache();
        $modeBefore = fileperms($victim);

        $installPath = $this->vendorDir.'/attacker/pkg';
        $this->ensureDirectoryExistsAndClear($installPath.'/bin');
        // bin/pwn is a symlink escaping the package to the victim file (GHSA-96h3-5x6v-m776).
        if (!@symlink('../../../../victim.sh', $installPath.'/bin/pwn')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertFileDoesNotExist($this->binDir.'/pwn', 'No vendor/bin proxy must be created for an escaping symlink bin');
        clearstatcache();
        self::assertSame($modeBefore, fileperms($victim), 'A bin symlink escaping the package dir must not be chmod\'d');
    }

    /**
     * @dataProvider provideSymlinkedPackageBins
     * @requires function symlink
     */
    public function testInstallBinaryDoesNotChmodFilesOfSymlinkedPackage(string $bin, string $contents, bool $expectWarning): void
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn([$bin]);

        $sourceDir = $this->rootDir.'/source';
        self::ensureDirectoryExistsAndClear($sourceDir);
        file_put_contents($sourceDir.'/'.$bin, $contents);
        chmod($sourceDir.'/'.$bin, 0600);
        clearstatcache();
        $modeBefore = fileperms($sourceDir.'/'.$bin);

        self::ensureDirectoryExistsAndClear($this->vendorDir.'/foo');
        $installPath = $this->vendorDir.'/foo/bar';
        if (!@symlink($sourceDir, $installPath)) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $io = new BufferIO();
        $installer = new BinaryInstaller($io, $this->binDir, 'auto', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertFileExists($this->binDir.'/'.$bin);
        clearstatcache();
        self::assertSame($modeBefore, fileperms($sourceDir.'/'.$bin));
        self::assertSame($expectWarning, str_contains($io->getOutput(), 'is not executable'));
    }

    public static function provideSymlinkedPackageBins(): array
    {
        return [
            'shell script' => ['script.sh', "#!/bin/sh\necho foo\n", true],
            'php script' => ['script.php', "#!/usr/bin/env php\n<?php echo 'foo';\n", false],
        ];
    }

    public function testInstallBinaryRejectsTraversingBinPath(): void
    {
        // ".." bin metadata can reach BinaryInstaller without passing through the solver-time
        // ValidatingArrayLoader::validatePackage() check, e.g. via the ensureBinariesPresence()
        // re-generation loop which reads packages straight from installed.json.
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['../../../victim.sh']);

        $victim = $this->rootDir.'/victim.sh';
        file_put_contents($victim, "#!/bin/sh\necho pwned\n");
        chmod($victim, 0600);
        clearstatcache();
        $modeBefore = fileperms($victim);

        $installPath = $this->vendorDir.'/attacker/pkg';
        $this->ensureDirectoryExistsAndClear($installPath);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertFileDoesNotExist($this->binDir.'/victim.sh', 'No vendor/bin proxy must be created for a traversing bin');
        clearstatcache();
        self::assertSame($modeBefore, fileperms($victim), 'A bin escaping the package dir via ".." must not be chmod\'d');
    }

    public function testPhpProxyDoesNotRunCodeInjectedViaTheBinPath(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The bin path of this test cannot be created on Windows');
        }

        // every segment of a bin path is package controlled, incl. the directory names below.
        // installBinaries() refuses this path outright, so go through the generator directly to
        // keep the escaping itself covered.
        $bin = "a*/ namespace Injected; echo 'PWNED'; /* x/binary";
        $installPath = $this->vendorDir.'/attacker/pkg';
        $this->fs->ensureDirectoryExists($installPath.'/'.dirname($bin));
        file_put_contents($installPath.'/'.$bin, "<?php\n\necho 'success '.\$_SERVER['argv'][1];");

        $proxy = $this->generateProxy($installPath.'/'.$bin, $this->binDir.'/binary');

        // the first comment terminator of the proxy must be the one ending its own docblock
        $docblockEnd = strpos($proxy, '*/');
        self::assertNotFalse($docblockEnd);
        self::assertStringContainsString('@generated', substr($proxy, 0, $docblockEnd), 'The bin path must not be able to close the docblock');

        $proc = new ProcessExecutor();
        $proc->execute(ProcessExecutor::escape($this->binDir.'/binary').' arg', $output);
        self::assertSame('', $proc->getErrorOutput());
        self::assertSame('success arg', $output, 'The proxy must run the bin and nothing else');
    }

    /**
     * Writes out the unixy proxy the installer would generate, bypassing installBinaries()
     */
    private function generateProxy(string $bin, string $link): string
    {
        $installer = new BinaryInstaller($this->io, $this->binDir, 'proxy', $this->fs);
        $method = new \ReflectionMethod($installer, 'generateUnixyProxyCode');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $proxy = $method->invoke($installer, $bin, $link);

        file_put_contents($link, $proxy);
        chmod($link, 0755);
        chmod($bin, 0755);

        return $proxy;
    }

    /**
     * @dataProvider injectedBinFilenameProvider
     */
    public function testShProxyDoesNotRunCodeInjectedViaTheBinFilename(string $binFile): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The bin filenames of this test cannot be created on Windows');
        }

        // installBinaries() refuses these filenames outright, so go through the generator directly
        // to keep the escaping itself covered
        $installPath = $this->vendorDir.'/attacker/pkg';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/'.$binFile, "#!/bin/sh\nprintf 'success %s' \"\$1\"\n");

        $this->generateProxy($installPath.'/'.$binFile, $this->binDir.'/'.$binFile);

        $proc = new ProcessExecutor();
        $proc->execute(ProcessExecutor::escape($this->binDir.'/'.$binFile).' arg', $output);
        self::assertSame('', $proc->getErrorOutput());
        self::assertSame('success arg', $output, 'The proxy must run the bin and nothing else');
    }

    /**
     * @dataProvider notCarriedOverShebangProvider
     */
    public function testPhpProxyOnlyCarriesOverAPlainPhpShebang(string $shebang): void
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['binary']);

        $installPath = $this->vendorDir.'/attacker/pkg';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/binary', $shebang."\n<?php\n\necho 'success';");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'proxy', $this->fs);
        $installer->installBinaries($package, $installPath);

        $proxy = (string) file_get_contents($this->binDir.'/binary');
        self::assertStringStartsWith("#!/usr/bin/env php\n", $proxy, 'An unsafe shebang must not be carried over');
        self::assertStringNotContainsString($shebang, $proxy);
    }

    /**
     * @dataProvider carriedOverShebangProvider
     */
    public function testPhpProxyCarriesOverAPhpShebangWithItsArguments(string $shebang): void
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['binary']);

        $installPath = $this->vendorDir.'/foo/bar';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/binary', $shebang."\n<?php\n\necho 'success';");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'proxy', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertStringStartsWith($shebang."\n", (string) file_get_contents($this->binDir.'/binary'));
    }

    public static function carriedOverShebangProvider(): array
    {
        return [
            'env php' => ['#!/usr/bin/env php'],
            'versioned php with options' => ['#!/usr/bin/php8.1 -dmemory_limit=-1'],
            'env split string' => ['#!/usr/bin/env -S php -d x=1'],
        ];
    }

        public function testWindowsProxyEscapesTheTargetPath(): void
    {
        $installPath = $this->vendorDir.'/foo/bar/a&b';
        $this->fs->ensureDirectoryExists($installPath);
        file_put_contents($installPath.'/bin%x', "#!/bin/sh\nprintf hi\n");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $method = new \ReflectionMethod($installer, 'generateWindowsProxyCode');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $bat = $method->invoke($installer, $installPath.'/bin%x', $this->binDir.'/bin%x.bat');

        // the quoted SET keeps cmd.exe from acting on the & of the path, and the % is doubled as a
        // batch file collapses %% back to a single %
        self::assertStringContainsString("SET \"BIN_TARGET=%~dp0/../vendor/foo/bar/a&b/bin%%x\"\r\n", $bat);
        self::assertStringContainsString("SET \"COMPOSER_RUNTIME_BIN_DIR=%~dp0\"\r\n", $bat);
    }

    public function testWindowsProxyFallsBackToPhpForAnUnsafeShebang(): void
    {
        $installPath = $this->vendorDir.'/attacker/pkg';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/binary', "#!/usr/bin/env php\" \" & calc.exe\n<?php\n\necho 'success';");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $method = new \ReflectionMethod($installer, 'generateWindowsProxyCode');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $bat = $method->invoke($installer, $installPath.'/binary', $this->binDir.'/binary.bat');

        self::assertStringNotContainsString('calc.exe', $bat);
        self::assertStringEndsWith("php \"%BIN_TARGET%\" %*\r\n", $bat);
    }

    public function testWindowsProxyRunsAnEnvSplitShebangWithItsInterpreter(): void
    {
        $installPath = $this->vendorDir.'/foo/bar';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/binary', "#!/usr/bin/env -S bash -e\necho 'success'");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $method = new \ReflectionMethod($installer, 'generateWindowsProxyCode');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $bat = $method->invoke($installer, $installPath.'/binary', $this->binDir.'/binary.bat');

        self::assertStringContainsString("SET \"BIN_TARGET=%~dp0/../vendor/foo/bar/binary\"\r\n", $bat);
        self::assertStringEndsWith("bash -e \"%BIN_TARGET%\" %*\r\n", $bat);
    }

    /**
     * @dataProvider phpShebangProvider
     */
    public function testWindowsProxyRunsPhpBinsThroughTheUnixyProxy(string $shebang): void
    {
        // the unixy proxy is what defines _composer_autoload_path, so the .bat must point at it
        // rather than at the bin itself, and the % of its own name must still be doubled
        $installPath = $this->vendorDir.'/foo/bar';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/bin%x', $shebang."<?php\n\necho 'success';");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $method = new \ReflectionMethod($installer, 'generateWindowsProxyCode');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $bat = $method->invoke($installer, $installPath.'/bin%x', $this->binDir.'/bin%x.bat');

        self::assertStringContainsString("SET \"BIN_TARGET=%~dp0/bin%%x\"\r\n", $bat);
    }

    public static function phpShebangProvider(): array
    {
        return [
            'no shebang' => [''],
            'env php' => ["#!/usr/bin/env php\n"],
            'versioned interpreter' => ["#!/usr/bin/php7.4\n"],
            'php with options' => ["#!/usr/bin/env php -d memory_limit=-1\n"],
        ];
    }

    public function testPhpProxyDocblockCannotBeBrokenOutOfWithALineBreak(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The bin path of this test cannot be created on Windows');
        }

        // the bin path embedded in the docblock is the one relative to the proxy, so it carries the
        // user's own project path too, which is not covered by isSafeBinPath()
        $installPath = $this->vendorDir."/foo/li\r\nne/pkg";
        $this->fs->ensureDirectoryExists($installPath);
        file_put_contents($installPath.'/binary', "<?php\n\necho 'success';");

        $proxy = $this->generateProxy($installPath.'/binary', $this->binDir.'/binary');

        $docblock = substr($proxy, 0, (int) strpos($proxy, '*/'));
        self::assertStringContainsString('@generated', $docblock);
        self::assertMatchesRegularExpression(
            '{\n \* This file includes the referenced bin path \(\.\./vendor/foo/li  ne/pkg/binary\)\n}',
            $docblock,
            'A line break in the bin path must not break out of its docblock line'
        );
    }

    /**
     * @dataProvider unrepresentableBinDirProvider
     */
    public function testFullCompatSkipsABinWhosePathCannotBeRepresentedInABatProxy(string $dirName): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The bin dir of this test cannot be created on Windows');
        }

        // these are unrepresentable in the .bat proxy, and the bin dir comes from the user's own
        // config rather than from the package, so isSafeBinPath() does not cover it
        $binDir = $this->rootDir.'/'.$dirName;
        $this->fs->ensureDirectoryExists($binDir);

        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['binary']);

        $this->io->expects($this->atLeastOnce())
            ->method('writeError')
            ->with($this->stringContains('cannot be used in a Windows bin proxy'));

        $installPath = $this->vendorDir.'/foo/bar';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/binary', "#!/bin/sh\nprintf hi\n");

        $installer = new BinaryInstaller($this->io, $binDir, 'full', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertFileDoesNotExist($binDir.'/binary');
        self::assertFileDoesNotExist($binDir.'/binary.bat');
    }

    public static function unrepresentableBinDirProvider(): array
    {
        return [
            'double quote' => ['bin"dir'],
            'line break' => ["bin\ndir"],
            'batch end of file' => ["bin\x1adir"],
        ];
    }

    public function testInstallBinaryRejectsBinPathWithMetacharacters(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('The bin filename of this test cannot be created on Windows');
        }

        // bins reach BinaryInstaller from sources ValidatingArrayLoader never sees, e.g. path
        // repositories or the ensureBinariesPresence() loop reading installed.json
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(['pwn$(id)']);

        $installPath = $this->vendorDir.'/attacker/pkg';
        self::ensureDirectoryExistsAndClear($installPath);
        file_put_contents($installPath.'/pwn$(id)', "#!/bin/sh\nprintf hi\n");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'proxy', $this->fs);
        $installer->installBinaries($package, $installPath);

        self::assertFileDoesNotExist($this->binDir.'/pwn$(id)', 'No proxy must be created for a bin path with metacharacters');
    }

    /**
     * @dataProvider safeBinPathProvider
     */
    public function testIsSafeBinPathAcceptsPathsPublishedPackagesUse(string $bin): void
    {
        self::assertTrue(BinaryInstaller::isSafeBinPath($bin));
    }

    public static function safeBinPathProvider(): array
    {
        return [
            'plain' => ['bin/console'],
            'space in directory' => ['bin/32 bit/wkhtmltopdf.exe'],
            'backslash separator' => ['src\yii'],
            'single quote' => ["bin/it's"],
            'dashes and dots' => ['bin/foo-bar.php'],
        ];
    }

    /**
     * @dataProvider binaryCallerProvider
     */
    public function testDetermineBinaryCaller(string $contents, string $expected): void
    {
        $bin = $this->rootDir.'/caller-bin';
        file_put_contents($bin, $contents);

        self::assertSame($expected, BinaryInstaller::determineBinaryCaller($bin));
    }

    public function testDetermineBinaryCallerForBatFiles(): void
    {
        self::assertSame('call', BinaryInstaller::determineBinaryCaller($this->rootDir.'/does-not-exist.bat'));
        self::assertSame('call', BinaryInstaller::determineBinaryCaller($this->rootDir.'/does-not-exist.exe'));
    }

    public static function binaryCallerProvider(): array
    {
        return [
            'env php' => ["#!/usr/bin/env php\n<?php", 'php'],
            'sh' => ["#!/bin/sh\n", 'sh'],
            'sh with argument' => ["#!/bin/sh -e\n", 'sh -e'],
            'php with options' => ["#!/usr/bin/env php -d memory_limit=-1\n", 'php -d memory_limit=-1'],
            'versioned interpreter' => ["#!/usr/bin/php7.4\n", 'php7.4'],
            'env with split string' => ["#!/usr/bin/env -S php -d x=1\n", 'php -d x=1'],
            'env with split string and no space' => ["#!/usr/bin/env -Sbash -e\n", 'bash -e'],
            'env with other options' => ["#!/usr/bin/env -i bash -e\n", 'env -i bash -e'],
            'bare env' => ["#!/usr/bin/env\n", 'php'],
            'php with -r' => ["#!/usr/bin/php -r\n", 'php -r'],
            'sh with -c' => ["#!/bin/sh -c\n", 'sh -c'],
            'cmd metacharacters in an argument' => ["#!/bin/sh -e & calc.exe\n", 'php'],
            'crlf line ending' => ["#!/usr/bin/env php\r\n<?php", 'php'],
            'trailing whitespace' => ["#!/usr/bin/env php  \n", 'php'],
            // the kernel only honors a "#!" at the very first byte, so this file has no shebang
            'leading whitespace' => ["  #!/bin/sh\n", 'php'],
            'no shebang' => ["<?php\n", 'php'],
            'cmd metacharacters' => ["#!/usr/bin/env php\" \" & calc.exe\n", 'php'],
            'command substitution' => ["#!/usr/bin/env php\$(id)\n", 'php'],
            'php open tag' => ["#!<?php echo 'PWNED'; ?>\n<?php", 'php'],
        ];
    }

    public static function notCarriedOverShebangProvider(): array
    {
        return [
            'php open tag' => ["#!<?php echo 'PWNED'; ?>"],
            'cmd metacharacters' => ['#!/usr/bin/env php" " & calc.exe'],
            'command substitution' => ['#!/usr/bin/env php$(id)'],
            // a non-php interpreter above a "<?php" body can only be there to get the proxy itself
            // handed to it, the body would not run either way
            'non-php interpreter' => ['#!/bin/sh'],
        ];
    }

    public static function injectedBinFilenameProvider(): array
    {
        return [
            'command substitution' => ['pwn$(echo INJECTED >&2)'],
            'backticks' => ['pwn`echo INJECTED >&2`'],
            'double quote' => ['pwn";echo INJECTED >&2;"'],
            'single quote' => ["pwn'quote"],
        ];
    }

    public static function executableBinaryProvider(): array
    {
        return [
            'simple php file' => [<<<'EOL'
<?php

echo 'success '.$_SERVER['argv'][1];
EOL
            ],
            'php file with shebang' => [<<<'EOL'
#!/usr/bin/env php
<?php

echo 'success '.$_SERVER['argv'][1];
EOL
            ],
            'phar file' => [
                base64_decode('IyEvdXNyL2Jpbi9lbnYgcGhwCjw/cGhwCgpQaGFyOjptYXBQaGFyKCd0ZXN0LnBoYXInKTsKCnJlcXVpcmUgJ3BoYXI6Ly90ZXN0LnBoYXIvcnVuLnBocCc7CgpfX0hBTFRfQ09NUElMRVIoKTsgPz4NCj4AAAABAAAAEQAAAAEACQAAAHRlc3QucGhhcgAAAAAHAAAAcnVuLnBocCoAAADb9n9hKgAAAMUDDWGkAQAAAAAAADw/cGhwIGVjaG8gInN1Y2Nlc3MgIi4kX1NFUlZFUlsiYXJndiJdWzFdO1SOC0IE3+UN0yzrHIwyspp9slhmAgAAAEdCTUI='),
            ],
            'shebang with strict types declare' => [<<<'EOL'
#!/usr/bin/env php
<?php declare(strict_types=1);

echo 'success '.$_SERVER['argv'][1];
EOL
            ],
            'php file with crlf shebang' => ["#!/usr/bin/env php\r\n<?php\n\necho 'success '.\$_SERVER['argv'][1];"],
            'shell script' => ["#!/bin/sh\nprintf 'success %s' \"\$1\"\n"],
        ];
    }

    private function createPackageWithBinary(string $name, string $bin, string $contents): Package
    {
        $package = new Package($name, '1.0.0.0', '1.0.0');
        $package->setBinaries([$bin]);

        $binPath = $this->vendorDir.'/'.$name.'/'.$bin;
        $this->fs->ensureDirectoryExists(dirname($binPath));
        file_put_contents($binPath, $contents);

        return $package;
    }

    /**
     * @return \Composer\Package\PackageInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected function createPackageMock()
    {
        return $this->getMockBuilder('Composer\Package\Package')
            ->setConstructorArgs([bin2hex(random_bytes(5)), '1.0.0.0', '1.0.0'])
            ->getMock();
    }
}
