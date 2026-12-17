<?php
/*
	shared_toolbox.php

	Part of XigmaNAS® (https://www.xigmanas.com).
	Copyright © 2018-2026 XigmaNAS® <info@xigmanas.com>.
	All rights reserved.

	Redistribution and use in source and binary forms, with or without
	modification, are permitted provided that the following conditions are met:

	1. Redistributions of source code must retain the above copyright notice, this
	   list of conditions and the following disclaimer.

	2. Redistributions in binary form must reproduce the above copyright notice,
	   this list of conditions and the following disclaimer in the documentation
	   and/or other materials provided with the distribution.

	THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
	ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
	WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
	DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT OWNER OR CONTRIBUTORS BE LIABLE FOR
	ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
	(INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES;
	LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND
	ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT
	(INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS
	SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.

	The views and conclusions contained in the software and documentation are those
	of the authors and should not be interpreted as representing official policies
	of XigmaNAS®, either expressed or implied.
*/

namespace services\nfsd;

use common\arr;
use common\sphere as mys;
use DOMDocument;

use function mwexec;
use function rc_exec_script;
use function rc_is_service_running;
use function updatenotify_clear;

/**
 *	Wrapper class for autoloading functions
 */
class shared_toolbox {
	private const NOTIFICATION_NAME = __NAMESPACE__;
	private const NOTIFICATION_PROCESSOR = 'process_notification';
	private const GSSD_SOCKET = '/var/run/gssd.sock';
/**
 *	Process notifications
 *	@param int $mode
 *	@param string $data
 *	@return int
 */
	public static function process_notification(int $mode,string $data) {
		$retval = 0;
		$sphere = setting_toolbox::init_sphere();
		updatenotify_clear($sphere->get_notifier(),$data);
		return $retval;
	}
	private static function is_flag_on(array $arr,string $key): bool {
		if(!array_key_exists($key,$arr)):
			return false;
		endif;
		$val = $arr[$key];
		return is_bool($val) ? $val : !in_array(strtolower(trim((string)$val)),['0','false','no','off'],true);
	}
	public static function is_gssd_config_enabled(): bool {
		global $config;

		return isset($config['nfsd']) && is_array($config['nfsd']) && self::is_flag_on($config['nfsd'],'gssd_enable');
	}
	public static function validate_opt_sec($raw,array $allowed,array &$input_errors,string $err_msg,array $existing = []): array {
		if(!is_array($raw)):
			$input_errors[] = $err_msg;
			return [];
		endif;
		$valid = [];
		foreach($raw as $flavor):
			if(is_string($flavor) && in_array($flavor,$allowed,true)):
				$valid[] = $flavor;
			else:
				$input_errors[] = $err_msg;
				break;
			endif;
		endforeach;
		$valid = array_values(array_unique($valid));
		if(empty($existing)):
			return $valid;
		endif;
		$kept = array_values(array_intersect($existing,$valid));
		return array_values(array_unique(array_merge($kept,$valid)));
	}
	private static function normalize_sec_flavors($flavors): array {
		$list = is_array($flavors) ? array_values(array_unique(array_filter($flavors,fn($v) => is_string($v) && $v !== ''))) : [];
		if(empty($list)):
			return ['sys'];
		endif;
		sort($list,SORT_STRING);
		return $list;
	}
	public static function is_kerberos_only_flavors($flavors): bool {
		return !in_array('sys',self::normalize_sec_flavors($flavors),true);
	}
	public static function has_kerberos_only_rules(): bool {
		global $config;

		foreach([$config['nfsd']['export']['param'] ?? [],$config['nfsd']['root']['param'] ?? []] as $rows):
			if(!is_array($rows)):
				continue;
			endif;
			foreach($rows as $row):
				if(is_array($row) && self::is_flag_on($row,'enable') && self::is_kerberos_only_flavors($row['param'] ?? [])):
					return true;
				endif;
			endforeach;
		endforeach;
		return false;
	}
	private static function normalize_cidr(string $network): string {
		$network = trim($network);
		if($network === ''):
			return '';
		endif;
		[$ip,$prefix] = array_pad(explode('/',$network,2),2,null);
		$bin = @inet_pton($ip);
		if($bin === false):
			return strtolower($network);
		endif;
		$bits = strlen($bin) * 8;
		$len = (isset($prefix) && ctype_digit($prefix)) ? min((int)$prefix,$bits) : $bits;
		$masked = '';
		for($i = 0;$i < strlen($bin);$i++):
			$rem = max(0,min(8,$len - ($i * 8)));
			$mask = ($rem === 0) ? 0 : ((0xff << (8 - $rem)) & 0xff);
			$masked .= chr(ord($bin[$i]) & $mask);
		endfor;
		return inet_ntop($masked) . '/' . $len;
	}
	private static function row_scope_key(array $row,bool $by_fs): ?string {
		$client = self::normalize_cidr((string)($row['network'] ?? ''));
		if(!$by_fs):
			return $client;
		endif;
		$raw_path = trim((string)($row['path'] ?? ''));
		if($raw_path === ''):
			return null;
		endif;
		$path = rtrim($raw_path,'/') ?: '/';
		$st = @stat($path);
		return (is_array($st) ? ('dev:' . $st['dev']) : ('path:' . $path)) . '|' . $client;
	}
	public static function has_sec_conflict(array $candidate,array $rows,$skip_id,bool $by_fs): bool {
		$target_scope = self::row_scope_key($candidate,$by_fs);
		if(!isset($target_scope)):
			return false;
		endif;
		$target_sec = implode(':',self::normalize_sec_flavors($candidate['param'] ?? []));
		foreach($rows as $id => $row):
			if($skip_id !== null && $id === $skip_id):
				continue;
			endif;
			if(!is_array($row) || !self::is_flag_on($row,'enable')):
				continue;
			endif;
			if(self::row_scope_key($row,$by_fs) === $target_scope && implode(':',self::normalize_sec_flavors($row['param'] ?? [])) !== $target_sec):
				return true;
			endif;
		endforeach;
		return false;
	}
	public static function sync_gssd_service(bool $want_gssd): int {
		$available = is_executable('/etc/rc.d/gssd') && is_executable('/usr/sbin/gssd');
		if(!$want_gssd):
			if(is_executable('/etc/rc.d/gssd')):
				rc_exec_script('/etc/rc.d/gssd forcestop');
			endif;
			return mwexec('/usr/local/sbin/rconf service disable gssd');
		endif;
		if(!$available):
			mwexec('/usr/local/sbin/rconf service disable gssd');
			return 1;
		endif;
		$retval = mwexec('/usr/local/sbin/rconf service enable gssd');
		if(rc_is_service_running('gssd') !== 0):
			$retval |= rc_exec_script('/etc/rc.d/gssd start');
		elseif(!file_exists(self::GSSD_SOCKET)):
			$retval |= rc_exec_script('/etc/rc.d/gssd restart');
		endif;
		return $retval;
	}
/**
 *	Configure shared sphere settings
 *	@global array $config
 *	@param mys\root $sphere
 */
	public static function init_sphere(mys\root $sphere) {
		global $config;

		$sphere->
			set_notifier(self::NOTIFICATION_NAME)->
			set_notifier_processor(sprintf('%s::%s',self::class,self::NOTIFICATION_PROCESSOR))->
			set_enadis(true)->
			add_page_title(gettext('Services'),gettext('NFS'),gettext('Settings'));
		$sphere->grid = &arr::make_branch($config,'nfsd');
	}
/**
 *	Add the tab navigation menu of this sphere
 *	@param DOMDocument $document
 *	@return int
 */
	public static function add_tabnav(DOMDocument $document) {
		$retval = 0;
		$document->
			add_area_tabnav()->
				add_tabnav_upper()->
					ins_tabnav_record('services_nfs.php',gettext('Settings'),gettext('Reload page'),true)->
					ins_tabnav_record('services_nfs_export.php',gettext('Export'))->
					ins_tabnav_record('services_nfs_root.php',gettext('Root Directory'));
		return $retval;
	}
}
