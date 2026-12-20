"""Verify the provider installation and record runtime provenance and notices."""
import hashlib
from importlib.metadata import distribution, distributions
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tomllib

import serena.repl.api.lsp_api as serena_lsp_api
import serena_mago.server
import symple_php_domain
import symple_php_domain.ast_query
import symple_php_domain.config_ast
import symple_php_domain.container
import symple_php_domain.diagnostics
import symple_php_domain.docs
import symple_php_domain.freshness
import symple_php_domain.graph
import symple_php_domain.intelligence
import symple_php_domain.models
import symple_php_domain.positions
import symple_php_domain.symfony
import symple_serena_backend
import symple_serena_backend.ast_api
import symple_serena_backend.backend
import symple_serena_backend.composite_ls
import symple_serena_backend.docs_api
import symple_serena_backend.freshness
import symple_serena_backend.intel_api
import symple_serena_backend.lsp_api
import symple_serena_backend.symfony_api


ROOT = Path("/opt/mago-serena-provider")
LICENSES = ROOT / "licenses"
PATCHES = ROOT / "patches"


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def command(*arguments):
    return subprocess.check_output(arguments, text=True).strip()


def collect_licenses(php_version):
    php_license = LICENSES / "php" / "LICENSE"
    php_license.parent.mkdir()
    with tarfile.open("/usr/src/php.tar.xz") as source:
        with source.extractfile(f"php-{php_version}/LICENSE") as f:
            php_license.write_bytes(f.read())
    python_license = LICENSES / "python-runtime"
    python_license.mkdir()
    shutil.copy2(Path(sys.base_prefix, "lib", f"python{sys.version_info.major}.{sys.version_info.minor}", "LICENSE.txt"), python_license)
    for package in distributions():
        for file in package.files or []:
            if "licenses" not in file.parts or ".." in file.parts or file.is_absolute():
                continue
            source = package.locate_file(file)
            if source.is_file():
                target = LICENSES / "python" / package.metadata["Name"] / file.name
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(source, target)
    serena_licenses = LICENSES / "python" / "serena-agent"
    for filename in ("LICENSE", "GPL-3.0-or-later.txt", "MIT.txt"):
        if not (serena_licenses / filename).is_file():
            raise RuntimeError(f"Serena notice is missing: {filename}")
    for filename in ("LICENSE", "THIRD_PARTY_NOTICES.md"):
        if not (LICENSES / "symfony-lsp" / filename).is_file():
            raise RuntimeError(f"Symfony LSP notice is missing: {filename}")


def main(php_image, python_image, uv_image, composer_image, rust_image, uv_version):
    lock = Path("uv.lock")
    serena_pin = next(package for package in tomllib.loads(lock.read_text())["package"]
                      if package["name"] == "serena-agent")
    serena_dist = distribution("serena-agent")
    serena_source = json.loads(serena_dist.read_text("direct_url.json"))["vcs_info"]["commit_id"]
    if serena_source != serena_pin["source"]["git"].rsplit("#", 1)[1]:
        raise RuntimeError("Installed Serena source revision differs from the provider lock")
    backend, composite_id, base_id = symple_serena_backend.verify_registered_backend()
    domain_dist = distribution("symple-php-domain")
    backend_dist = distribution("symple-serena-backend")
    domain_files = {
        Path(module.__file__).name: digest(Path(module.__file__).resolve())
        for module in (
            symple_php_domain,
            symple_php_domain.ast_query,
            symple_php_domain.config_ast,
            symple_php_domain.container,
            symple_php_domain.diagnostics,
            symple_php_domain.docs,
            symple_php_domain.freshness,
            symple_php_domain.graph,
            symple_php_domain.intelligence,
            symple_php_domain.models,
            symple_php_domain.positions,
            symple_php_domain.symfony,
        )
    }
    backend_files = {
        Path(module.__file__).name: digest(Path(module.__file__).resolve())
        for module in (
            symple_serena_backend,
            symple_serena_backend.ast_api,
            symple_serena_backend.backend,
            symple_serena_backend.composite_ls,
            symple_serena_backend.docs_api,
            symple_serena_backend.freshness,
            symple_serena_backend.intel_api,
            symple_serena_backend.lsp_api,
            symple_serena_backend.symfony_api,
        )
    }
    php_version = command("php", "-r", "echo PHP_VERSION;")
    collect_licenses(php_version)
    packages = ROOT / "os-packages.txt"
    packages.write_text(command("dpkg-query", "-W") + "\n")
    binary = Path("/usr/local/bin/mago")
    symfony_binary = Path("/usr/local/bin/symfony-lsp")
    composite_class = composite_id.get_ls_class()
    base_class = base_id.get_ls_class()
    identity = {
        "base_image": php_image,
        "build_images": {"python": python_image, "uv": uv_image, "composer": composer_image, "rust": rust_image},
        "debian_snapshot": Path("/opt/debian-snapshot.txt").read_text().strip(),
        "os_packages_sha256": digest(packages),
        "php": php_version,
        "php_extensions": sorted(command("php", "-r", "echo implode(PHP_EOL, get_loaded_extensions());").splitlines()),
        "composer": command("composer", "--no-ansi", "--version").splitlines()[0],
        "python": sys.version.split()[0],
        "uv": uv_version,
        "uv_lock_sha256": digest(lock),
        "serena": serena_dist.version,
        "serena_source_sha": serena_source,
        "serena_lsp_api_sha256": digest(Path(serena_lsp_api.__file__).resolve()),
        "serena_backend_key": backend.get_key(),
        "serena_backend_class": f"{type(backend).__module__}.{type(backend).__qualname__}",
        "serena_backend_version": backend_dist.version,
        "serena_backend_sha256": backend_files,
        "symple_php_domain_version": domain_dist.version,
        "symple_php_domain_sha256": domain_files,
        "composite_adapter_key": composite_id.get_key(),
        "composite_adapter_class": f"{composite_class.__module__}.{composite_class.__qualname__}",
        "adapter_key": base_id.get_key(),
        "adapter_class": f"{base_class.__module__}.{base_class.__qualname__}",
        "adapter_source_sha": (ROOT / "poc-source.sha").read_text().strip(),
        "adapter_sha256": digest(Path(serena_mago.server.__file__)),
        "symfony_lsp": command(symfony_binary, "--version"),
        "symfony_lsp_binary_sha256": digest(symfony_binary),
        "mago": command(binary, "--version"),
        "mago_binary_sha256": digest(binary),
        "mago_source_sha": (ROOT / "mago-source.sha").read_text().strip(),
        "mago_lsp_source_sha": (ROOT / "mago-lsp-source.sha").read_text().strip(),
        "mago_lsp_base_sha": (ROOT / "mago-lsp-base.sha").read_text().strip(),
        "mago_rust_version": (ROOT / "rust-version.txt").read_text().strip(),
        "mago_cargo_lock_sha256": digest(LICENSES / "mago/Cargo.lock"),
        "mago_patch_sha256": {patch.name: digest(patch) for patch in sorted(PATCHES.glob("mago-*.patch"))},
    }
    (ROOT / "identity.json").write_text(json.dumps(identity, indent=2) + "\n")


if __name__ == "__main__":
    main(*sys.argv[1:])
