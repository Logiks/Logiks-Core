<?php
/*
 * Cache Driver With Files as the base for all operations
 *
 * Author: Bismay Kumar Mohapatra bismay4u@gmail.com on 10/03/2015
 * Version: 1.0
 */
if(!defined('ROOT')) exit('No direct script access allowed');

class FilesCacheDriver extends AbstractCacheDriver {

	protected $cacheTag=null;
	protected $params=null;

	protected $cacheFolder=null;

	private $cacheResource=array();
	private $toUpdateResource=array();
	private $groupSize=array();

	//Size guards (bytes) to stop a single group file from growing without bound
	protected $maxItemSize=1048576;		//1MB  : larger values are not cached
	protected $maxGroupSize=8388608;	//8MB  : oldest keys are evicted beyond this

	public function __construct($srcTag,$params) {
		parent::__construct();
		$this->cacheTag=$srcTag;
		$this->params=$params;

		if(is_array($params)) {
			if(isset($params['max_item_size'])) $this->maxItemSize=intval($params['max_item_size']);
			if(isset($params['max_group_size'])) $this->maxGroupSize=intval($params['max_group_size']);
		}

		$this->getCacheFolder();
	}
	//Creates and manages the cache folder that is used By DataCache
	public function getCacheFolder() {
		$this->cacheFolder=ROOT.CACHE_FOLDER."{$this->cacheTag}/";
		if(defined("SITENAME")) {
			$this->cacheFolder.=SITENAME."/";
		}
		if(!file_exists($this->cacheFolder)) {
			mkdir($this->cacheFolder,0777,true);
		}
		if(!file_exists($this->cacheFolder)) {
			if(!is_writable(dirname($this->cacheFolder))) {
				trigger_logikserror("Cache Folder Is ReadOnly. Failed To Create Cache");
				exit();
			}
			mkdir($this->cacheFolder, 0777, true);
			if (!file_exists($this->cacheFolder)) {
				trigger_logikserror("Cache Folder Is ReadOnly. Failed To Create Cache");
				exit();
			} else {
				//chmod($this->cacheFolder, 0777);
			}
		}
		if(!is_writable($this->cacheFolder)) {
			trigger_logikserror("Cache {$this->cacheTag} Not Writable");
		}

		file_put_contents(dirname($this->cacheFolder)."/.htaccess", "Deny from all");

		return $this->cacheFolder;
	}

	private function getCacheFile($group) {
		$fx=$this->cacheFolder."{$group}";//.cache
		return $fx;
	}

	//Reads Cache from Local/Remote Sources
	public function cache_get($group,$key) {
		$this->testGroup($group);

		if(isset($this->cacheResource[$group][$key])) return $this->cacheResource[$group][$key];
		else return false;
	}

	//Writes Cache to Local/Remote Sources
	public function cache_set($group,$key,$data) {
		$this->testGroup($group);

		//Nothing changed, avoid rewriting the whole group file
		if(array_key_exists($key,$this->cacheResource[$group]) && $this->cacheResource[$group][$key]===$data) {
			return true;
		}

		$itemSize=strlen(serialize($data));
		if($itemSize>$this->maxItemSize) {
			//Too large for the shared group file; drop any stale copy and skip caching
			if(array_key_exists($key,$this->cacheResource[$group])) {
				unset($this->cacheResource[$group][$key]);
				$this->toUpdateResource[]=$group;
			}
			return false;
		}

		if(array_key_exists($key,$this->cacheResource[$group])) {
			$this->groupSize[$group]-=strlen(serialize($this->cacheResource[$group][$key]));
			unset($this->cacheResource[$group][$key]);	//re-insert at end (most recent)
		}
		$this->cacheResource[$group][$key]=$data;
		$this->groupSize[$group]+=$itemSize;

		//Evict oldest entries while the group is over budget
		while($this->groupSize[$group]>$this->maxGroupSize && count($this->cacheResource[$group])>1) {
			reset($this->cacheResource[$group]);
			$oldKey=key($this->cacheResource[$group]);
			$this->groupSize[$group]-=strlen(serialize($this->cacheResource[$group][$oldKey]));
			unset($this->cacheResource[$group][$oldKey]);
		}

		$this->toUpdateResource[]=$group;

		return true;
	}

	//Deletes Cache from/to Local/Remote Sources
	public function cache_delete($group,$key) {
		$this->testGroup($group);

		if(!array_key_exists($key,$this->cacheResource[$group])) return true;

		$this->groupSize[$group]-=strlen(serialize($this->cacheResource[$group][$key]));
		unset($this->cacheResource[$group][$key]);
		$this->toUpdateResource[]=$group;

		return true;
	}

	//Saves if required the whole Cache To System If Required
	public function cache_dump() {
		$this->toUpdateResource=array_unique($this->toUpdateResource);
		foreach ($this->toUpdateResource as $group) {
			$groupFile=$this->getCacheFile($group);
			//Atomic write: temp file + rename, so concurrent requests never interleave
			$tmpFile=$groupFile.".".uniqid("",true).".tmp";
			if(file_put_contents($tmpFile,serialize($this->cacheResource[$group]),LOCK_EX)!==false) {
				if(!@rename($tmpFile,$groupFile)) {
					@unlink($tmpFile);
				}
			}
		}
	}

	//Last Updated This Key On
	public function cache_lastUpdated($group,$key) {
		$fx=$this->getCacheFile($group);
		if(!file_exists($fx)) {
			return filemtime($fx);
		} else {
			return time();
		}
	}

	//Is Cache Expired
	public function cache_isexpired($group,$key) {
		$fx=$this->getCacheFile($group);
		if(!file_exists($fx)) return true;
		$tm=time()-filemtime($fx);
		$diff=intval(getConfig("CACHE_EXPIRY"))-$tm;
		if($diff<0) {
			return true;
		} else {
			return false;
		}
	}

	//Is Cache Exists
	public function cache_exists($group,$key) {
		$fx=$this->getCacheFile($group);
		return file_exists($fx);
	}

	//Remove all cache for the $resource
	public function cache_purge($group=null) {
		if($group!=null) {
			$fx=$this->getCacheFile($group);
			return unlink($fx);
		} else {
			$dir=$this->cacheFolder;
			$fs=scandir($dir);
			foreach ($fs as $f) {
				if(file_exists($dir.$f)) unlink($dir.$f);
			}
		}
		return false;
	}

	//Gets the cache stats
	public function cache_stats() {
		return array(
				"CACHE_FOLDER"=>$this->cacheFolder,
				"ALL_OK"=>(is_writable($this->cacheFolder) && is_dir($this->cacheFolder)),
			);
	}

	//All private functions
	//Unserialize that bypasses the global error handler (which ignores @) on corrupt data
	private function safeUnserialize($data) {
		set_error_handler(function(){ return true; });
		try {
			$out=unserialize($data);
		} catch(\Throwable $e) {
			$out=false;
		}
		restore_error_handler();
		return $out;
	}
	private function testGroup($group) {
		if(isset($this->cacheResource[$group])) {
			return $this->cacheResource[$group];
		}
		$gFile=$this->getCacheFile($group);
		$containerData=array();
		$this->groupSize[$group]=0;
		if(file_exists($gFile) && @filesize($gFile)>$this->maxGroupSize) {
			//Oversized group (from older unbounded writes): discard instead of loading into memory
			@unlink($gFile);
		} elseif(file_exists($gFile)) {
			$raw=@file_get_contents($gFile);
			$this->groupSize[$group]=($raw!==false)?strlen($raw):0;
			$containerData=($raw!==false)?$this->safeUnserialize($raw):false;
			if(!is_array($containerData)) {
				//Corrupt/partial cache file: discard it and start fresh
				@unlink($gFile);
				$containerData=array();
				$this->groupSize[$group]=0;
			}
		}
		$this->cacheResource[$group]=$containerData;
		return $this->cacheResource[$group];
	}
}
?>
