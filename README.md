# XigmaNAS `14.3.0.5` — NFSv4 Kerberos (`gssd` + `-sec=`)

This repository tracks upstream XigmaNAS SVN [`branches/14.3.0.5@10609`](https://svn.code.sf.net/p/xigmanas/code/branches/14.3.0.5) on `master`, with **`feat/nfs-kerberos`** (default branch) adding full **NFSv4 Kerberos (`gssd` + `-sec=sys:krb5:krb5i:krb5p`)** support across the WebGUI, `rc.d` startup scripts, build manifests, and FreeBSD `14.3-RELEASE` userland binaries.

---

## What's Added in `feat/nfs-kerberos`

### 1. WebGUI Support
- **`Services -> NFS -> Settings`** (`www/services_nfs.php`, `etc/inc/services/nfsd/setting_properties.php`):
  - Adds an **Enable Kerberos (gssd)** toggle persisted in `config.xml`.
  - Validates runtime prerequisites (`NFSv4`, `kgssapi`/`kgssapi_krb5` kernel modules, `/usr/sbin/gssd`, and `/etc/krb5.keytab`) when enabling, and blocks disabling while any export or V4 root still requires `krb5*`.
- **`Services -> NFS -> Exports` & `NFSv4 Root`** (`www/services_nfs_export_edit.php`, `www/services_nfs_root_edit.php`, `etc/inc/services/nfsd/grid_properties.php`, `export/row_properties.php`, `root/row_properties.php`):
  - Adds multi-select **`-sec=`** security flavor support (`sys`, `krb5`, `krb5i`, `krb5p`) for both `V4:` root entries and individual exports, preserving custom flavor order.
  - Adds CIDR normalization, Kerberos toggle cross-checks, and same-filesystem (`st_dev`) export policy conflict validation in `etc/inc/services/nfsd/shared_toolbox.php`.
- **WebGUI Scope Note**:
  - This branch manages **NFSv4 Kerberos toggles (`gssd_enable`) and `-sec=` export policies** in the WebGUI (alongside `nfsuserd_flags` / `nfs_server_vhost` under `System -> Advanced -> rc.conf`, all persisted in `/conf/config.xml`).
  - There is **intentionally no dedicated WebGUI page for `/etc/krb5.conf` or `/etc/krb5.keytab`** — both are provisioned once via SSH/SCP and persist across reboots on XigmaNAS Full installations (keeping private keytab material out of PHP upload/display paths). For Embedded (memory-disk) installations, store them on persistent storage and symlink via a PostInit script.

### 2. FreeBSD `rc.d` & `/var/etc/exports` Generation
- **New `etc/rc.d/gssd`**: Loads `kgssapi` / `kgssapi_krb5` kernel modules and manages the `/usr/sbin/gssd` daemon.
- **Updated `etc/rc.d/mountd`, `etc/rc.d/nfsd`, and `etc/rc.d/rcconf`**:
  - Emits `-sec=` options in `/var/etc/exports` for both `V4:` root declarations and share exports from `config.xml`.
  - Starts `gssd` and `nfsuserd` in proper order before `nfsd`, and syncs `gssd_enable` cleanly in `rcconf` without overriding explicit user entries under `//system/rcconf/param`.

### 3. Build Manifests
- `build/kernel-config/modules.files` and `build/xigmanas.files`: Includes `kgssapi.ko`, `kgssapi_krb5.ko`, `/usr/sbin/gssd`, `/etc/rc.d/gssd`, and `/usr/lib/ossl-modules/legacy.so` for full image rebuilds.

### 4. Bundled FreeBSD `14.3-RELEASE` Binaries (`deploy/fbsd143-krb5/`)
Stock XigmaNAS `14.3.0.5` strips `gssd` and OpenSSL's `legacy.so` module. To allow in-place hot deployment without rebuilding firmware, this branch bundles the exact matching binaries extracted from official FreeBSD `14.3-RELEASE` `base.txz`:
- `deploy/fbsd143-krb5/usr/sbin/gssd` (`37,872 B`, mode `0555`): NFSv4 Kerberos GSS daemon.
- `deploy/fbsd143-krb5/usr/lib/ossl-modules/legacy.so` (`124,400 B`, mode `0444`, OpenSSL **`3.0.16`**): Strictly matches XigmaNAS `14.3.0.5`'s `/lib/libcrypto.so.30` (`3.0.16`), resolving Heimdal Kerberos `krb5_init_context failed: 22` errors (missing OpenSSL 3 legacy provider) while avoiding cross-patch OpenSSL ABI crashes (`gssd` `signal 11`).

---

## Changed Files

- **WebGUI, `rc.d`, and build manifests (14 files)**:
  - `build/kernel-config/modules.files`
  - `build/xigmanas.files`
  - `etc/inc/services/nfsd/grid_properties.php`
  - `etc/inc/services/nfsd/setting_properties.php`
  - `etc/inc/services/nfsd/shared_toolbox.php`
  - `etc/inc/services/nfsd/export/row_properties.php`
  - `etc/inc/services/nfsd/root/row_properties.php`
  - `etc/rc.d/gssd`
  - `etc/rc.d/mountd`
  - `etc/rc.d/nfsd`
  - `etc/rc.d/rcconf`
  - `www/services_nfs.php`
  - `www/services_nfs_export_edit.php`
  - `www/services_nfs_root_edit.php`
- **FreeBSD `14.3-RELEASE` binaries (2 files)**:
  - `deploy/fbsd143-krb5/usr/sbin/gssd`
  - `deploy/fbsd143-krb5/usr/lib/ossl-modules/legacy.so`

---

## Quick In-Place Deployment (XigmaNAS `14.3.0.5` Full)

1. **Back up stock files** (`/conf/config.xml`, `/etc/inc/services/nfsd/`, `/etc/rc.d/{mountd,nfsd,rcconf}`, `/usr/local/www/services_nfs*.php`).
2. **Deploy updated files**:
   - Copy `etc/inc/services/nfsd/` and `etc/rc.d/{gssd,mountd,nfsd,rcconf}` to `/etc/...` (`chmod 0555 /etc/rc.d/gssd`).
   - Copy `www/services_nfs*.php` to `/usr/local/www/`.
   - Install binaries:
     - `deploy/fbsd143-krb5/usr/sbin/gssd` -> `/usr/sbin/gssd` (`0555`)
     - `deploy/fbsd143-krb5/usr/lib/ossl-modules/legacy.so` -> `/usr/lib/ossl-modules/legacy.so` (`0444`)
3. **Configure Kerberos prerequisites**:
   - Enable NTP and align timezone (clock skew > 5 minutes breaks Kerberos).
   - Install `/etc/krb5.conf` and `/etc/krb5.keytab` (`0600`, with AES256/AES128 keys for `nfs/<fqdn>@REALM`).
   - Add two `rc.conf` parameters under `System -> Advanced -> rc.conf` (`//system/rcconf/param`):
     - `nfsuserd_flags="-domain <your.ad.domain>"`
     - `nfs_server_vhost="<nas.fqdn>"` (ensures FreeBSD `nfsd` registers the matching SPN hostname)
4. **Enable in WebGUI**:
   - Under `Services -> NFS -> Settings`, enable **NFSv4** and **Enable Kerberos (gssd)** and apply.
   - Configure `-sec=` flavors (`sys` / `krb5` / `krb5i` / `krb5p`) on the `NFSv4 Root` and each export.

> **Note**: Future XigmaNAS firmware upgrades may overwrite PHP files, `rc.d` scripts, and installed binaries under `/usr/sbin` and `/usr/lib/ossl-modules`. Keep a backup and re-apply this branch after upgrading.
