<?php

use PHPUnit\Framework\TestCase;
use XcVm\Ministra\PortalHandler;

final class FilesystemCommandHardeningTest extends TestCase {
	public function testInstallerRejectsTraversalAndLinks(): void {
		$rDriver = <<<'PY'
import importlib.machinery, importlib.util, io, json, os, stat, sys, tarfile, tempfile, zipfile
loader = importlib.machinery.SourceFileLoader("xc_install", sys.argv[1])
mod = importlib.util.module_from_spec(importlib.util.spec_from_loader("xc_install", loader))
loader.exec_module(mod)
root = tempfile.mkdtemp()
results = {}
traversal_tar = ""
for name, kind in (("tar-traversal", "traversal"), ("tar-symlink", "symlink"), ("tar-hardlink", "hardlink")):
    path = os.path.join(root, name + ".tar.gz")
    with tarfile.open(path, "w:gz") as archive:
        member = tarfile.TarInfo("../escape" if kind == "traversal" else "link")
        if kind == "symlink": member.type, member.linkname = tarfile.SYMTYPE, "/etc/passwd"
        elif kind == "hardlink": member.type, member.linkname = tarfile.LNKTYPE, "target"
        else: member.size = 0
        archive.addfile(member, io.BytesIO())
    results[name] = mod.is_valid_tar(path)
    if kind == "traversal": traversal_tar = path
path = os.path.join(root, "runtime.tar.gz")
with tarfile.open(path, "w:gz") as archive:
    alias = tarfile.TarInfo("./bin/php/bin/phar")
    alias.type, alias.linkname = tarfile.SYMTYPE, "phar.phar"
    archive.addfile(alias)
    target = tarfile.TarInfo("./bin/php/bin/phar.phar")
    target.size = 3
    archive.addfile(target, io.BytesIO(b"php"))
results["panel-alias"] = mod.is_valid_tar(path)
with tarfile.open(path) as archive:
    archive.extractall(root, members=mod._safe_tar_members(archive, root, runtime_bundle=True))
    phar = os.path.join(root, alias.name)
    with open(phar, "rb") as f:
        results["runtime-copy"] = not os.path.islink(phar) and f.read() == b"php"
    dest = os.path.join(root, "installed")
    os.mkdir(dest, 0o700)
    mask = os.umask(0o077)
    try:
        mod._copy_runtime_files(os.path.join(root, "bin"), dest)
    finally:
        os.umask(mask)
    results["runtime-modes"] = [stat.S_IMODE(os.stat(p).st_mode) for p in (dest, os.path.join(dest, "php/bin"))]
    archive.getmember(alias.name).linkname = "../other"
    try:
        list(mod._safe_tar_members(archive, root, runtime_bundle=True))
        results["other-alias"] = True
    except ValueError:
        results["other-alias"] = False
for name, entry, mode in (("zip-traversal", "../escape", 0), ("zip-symlink", "link", stat.S_IFLNK | 0o777)):
    path = os.path.join(root, name + ".zip")
    with zipfile.ZipFile(path, "w") as archive:
        info = zipfile.ZipInfo(entry)
        info.create_system = 3
        info.external_attr = mode << 16
        archive.writestr(info, "/etc/passwd" if mode else "")
    results[name] = mod.is_valid_zip(path)
loader = importlib.machinery.SourceFileLoader("xc_update", sys.argv[2])
update = importlib.util.module_from_spec(importlib.util.spec_from_loader("xc_update", loader))
loader.exec_module(update)
try:
    update.extract_archive(traversal_tar, os.path.join(root, "update"))
    results["update-traversal"] = True
except RuntimeError:
    results["update-traversal"] = False
print(json.dumps(results))
PY;
		$rFile = tempnam(sys_get_temp_dir(), 'xcsec9-');
		file_put_contents($rFile, $rDriver);
		$rRoot = dirname(__DIR__, 2);
		exec('python3 -B ' . escapeshellarg($rFile) . ' ' . escapeshellarg($rRoot . '/install') . ' ' . escapeshellarg($rRoot . '/src/update'), $rOutput, $rCode);
		@unlink($rFile);
		$this->assertSame(0, $rCode, implode("\n", $rOutput));
		$this->assertSame([
			'tar-traversal' => false,
			'tar-symlink' => false,
			'tar-hardlink' => false,
			'panel-alias' => false,
			'runtime-copy' => true,
			'runtime-modes' => [0700, 0750],
			'other-alias' => false,
			'zip-traversal' => false,
			'zip-symlink' => false,
			'update-traversal' => false,
		], json_decode(implode("\n", $rOutput), true));
	}

	public function testInstallerAndUpdaterUsePinnedSafePaths(): void {
		$rRoot = dirname(__DIR__, 2);
		$rInstall = (string) file_get_contents($rRoot . '/install');
		$rUpdate = (string) file_get_contents($rRoot . '/src/update');
		$this->assertStringNotContainsString('mariadb_repo_setup | bash', $rInstall);
		$this->assertStringNotContainsString('/var/lib/dpkg/lock-frontend', $rInstall);
		$this->assertStringContainsString('177F4010FE56CA3336300305F1656F24C74CD1D8', $rInstall);
		$this->assertStringContainsString('"redis-server"', $rInstall);
		$this->assertStringContainsString('"python3-guessit"', $rInstall);
		$this->assertStringContainsString('member.issym() or member.islnk()', $rUpdate);
		$this->assertStringNotContainsString('tar -zxf', $rUpdate);
		$this->assertStringContainsString('raise RuntimeError("post-update failed; service remains stopped")', $rUpdate);
		$this->assertMatchesRegularExpression('/except Exception.*if rPostUpdateFailed:.*service remains stopped/s', $rUpdate);
	}

	public function testUpdaterCleansDetachedProcessesAndRejectsFailedStart(): void {
		$rDriver = <<<'PY'
import importlib.machinery, importlib.util, json, sys
loader = importlib.machinery.SourceFileLoader("xc_update", sys.argv[1])
update = importlib.util.module_from_spec(importlib.util.spec_from_loader("xc_update", loader))
loader.exec_module(update)
calls = []
statuses = iter((0, 0, 0, 1))
def stopped(command):
    calls.append(command)
    return next(statuses)
update.os.system = stopped
update.stop_service()
start_calls = []
start_statuses = iter((0, 1))
def failed_start(command):
    start_calls.append(command)
    return next(start_statuses)
update.os.system = failed_start
update.time.sleep = lambda seconds: None
try:
    update.start_service()
    rejected = False
except RuntimeError:
    rejected = True
print(json.dumps({"calls": calls, "start_calls": start_calls, "rejected": rejected}))
PY;
		$rFile = tempnam(sys_get_temp_dir(), 'xc-update-service-');
		file_put_contents($rFile, $rDriver);
		$rUpdate = dirname(__DIR__, 2) . '/src/update';
		exec('python3 -B ' . escapeshellarg($rFile) . ' ' . escapeshellarg($rUpdate), $rOutput, $rCode);
		@unlink($rFile);
		$this->assertSame(0, $rCode, implode("\n", $rOutput));
		$this->assertSame([
			'calls' => [
				'sudo systemctl stop xc_vm',
				'pgrep -u xc_vm >/dev/null 2>&1',
				'sudo /bin/bash "' . dirname($rUpdate) . '/service" stop',
				'pgrep -u xc_vm >/dev/null 2>&1',
			],
			'start_calls' => [
				'sudo systemctl start xc_vm',
				'sudo systemctl is-active --quiet xc_vm',
			],
			'rejected' => true,
		], json_decode(implode("\n", $rOutput), true));
	}

	public function testMalformedPortalCacheFailsClosed(): void {
		if (!function_exists('igbinary_unserialize')) {
			$this->markTestSkipped('igbinary is not installed');
		}
		$rFile = tempnam(sys_get_temp_dir(), 'xcsec9-cache-');
		file_put_contents($rFile, 'not igbinary');
		$rMethod = new ReflectionMethod(PortalHandler::class, 'cacheArray');
		$rMethod->setAccessible(true);
		$this->assertSame([], $rMethod->invoke(null, $rFile));
		file_put_contents($rFile, igbinary_serialize(['info' => ['id' => 7]]));
		$this->assertSame(['info' => ['id' => 7]], $rMethod->invoke(null, $rFile));
		@unlink($rFile);
	}

	public function testDbAndConfigValuesNeverEnterAShellCommand(): void {
		$rRoot = dirname(__DIR__, 2) . '/src/';
		$rSignals = (string) file_get_contents($rRoot . 'Cli/Commands/SignalsCommand.php');
		$rSender = (string) file_get_contents($rRoot . 'Streaming/Delivery/SignalSender.php');
		$this->assertStringNotContainsString('wget --timeout', $rSignals);
		$this->assertStringContainsString("FILTER_VALIDATE_URL", $rSignals);
		$this->assertStringNotContainsString('shell_exec($rFFMPEG_CPU', $rSender);
		$this->assertStringNotContainsString('passthru($rFFMPEG_CPU', $rSender);
		$this->assertStringContainsString('proc_open($rArgv', $rSender);
		$this->assertStringContainsString('realpath(STREAMS_PATH', $rSender);
	}

	public function testUnsupportedBundledRuntimesAreGone(): void {
		$rRoot = dirname(__DIR__, 2);
		foreach (['src/bin/guess', 'src/bin/redis/redis-server', 'src/Public/assets/admin/js/vendor.min.js',
			'src/Public/assets/player/js/bootstrap.bundle.min.js', 'src/Public/assets/player/js/jquery-3.5.1.min.js'] as $rRemoved) {
			$this->assertFileDoesNotExist($rRoot . '/' . $rRemoved);
		}
		$rSwal = (string) file_get_contents($rRoot . '/src/Public/assets/admin/vendor/libs/sweetalert2/sweetalert2.js');
		$this->assertStringContainsString('sweetalert2 v11.26.25', $rSwal);
	}
}
