<?php
/*
 * Attachment related functions: upload files and link them to a record, or delete them again.
 *
 * Usage (in a service command, for a form posting the files):
 *     loadHelpers("attachments");
 *     processAttachments();        // saves $_FILES and links them to the record named in $_POST
 *     deleteAttachments();         // deletes one attachment named by $_POST['path']
 *
 * POST parameters (processAttachments): forTable, forIDVal, [forIDCol=id], and for every file field the
 * form name is the column that receives the link(s); [<field>] is the storage target "fs#folder/" or "db#table".
 * POST parameters (deleteAttachments): path, [src], forTable, forIDVal, [forIDCol=id], name (the column).
 *
 * Which tables and columns may be written, and which database tables may store files, must be declared
 * in config/jsonConfig/attachments.json or apps/<app>/config/attachments.json. Nothing is writable by default:
 *
 *     { "GLOBALS": {
 *         "db": "app",                                       // "app" or "core" connection
 *         "targets":   { "orders": ["documents", "photos"] },  // table => columns that may hold links
 *         "db_stores": ["files"],                            // tables that may store file contents (db#files)
 *         "folders":   ["attachments"],                      // sub-folders of usermedia/ ("fs#attachments/")
 *         "extensions": ["jpg","png","pdf"]                  // optional, default list below
 *     } }
 *
 * Security: the user must be logged in; folders, table and column names come from the allow-list, never
 * from the request alone; file type is checked by extension and by the real content type; stored files get
 * generated names; every query uses bound parameters.
 *
 * Author: Bismay Kumar Mohapatra bismay4u@gmail.com
 * Author: Kshyana Prava kshyana23@gmail.com
 * Version: 2.0
 */
if(!defined('ROOT')) exit('No direct script access allowed');

if(!function_exists("deleteAttachments")) {

	//Pluggable seam, so tests can replace the one function that only works on real HTTP uploads.
	if(!function_exists("attachmentMoveUploadedFile")) {
		function attachmentMoveUploadedFile($from,$to) {
			return move_uploaded_file($from,$to);
		}
	}

	//Settings from attachments.json, merged over safe defaults.
	if(!function_exists("attachmentConfig")) {
	function attachmentConfig() {
		$cfg=array("db"=>"app","targets"=>array(),"db_stores"=>array(),"folders"=>array("attachments"),
				"extensions"=>array("jpg","jpeg","png","gif","webp","pdf","txt","csv","json","zip","docx","xlsx"));
		$user=function_exists("loadJSONConfig")?loadJSONConfig("attachments"):false;
		if(is_array($user)) {
			foreach(array("db","targets","db_stores","folders","extensions") as $k) {
				if(isset($user[$k])) $cfg[$k]=$user[$k];
			}
		}
		return $cfg;
	}
	}

	if(!function_exists("attachmentUserLoggedIn")) {
	function attachmentUserLoggedIn() {
		if(function_exists("session_check")) return session_check(false,false);
		return false;
	}
	}

	if(!function_exists("attachmentDb")) {
	function attachmentDb($cfg) {
		return ($cfg['db']==="core")?_db(true):_db();
	}
	}

	function attachmentTable($name) {
		return is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',$name);
	}

	/*
	 * Parses a storage target: "fs#folder/" (default "fs#attachments/") or "db#table".
	 * Returns array(type, folder-or-table) or false when the target is not on the allow-list.
	 */
	function attachmentStore($src,$cfg) {
		if(!is_string($src) || strlen($src)==0) $src="fs#attachments/";
		if(strpos($src,"db#")===0) {
			$table=substr($src,3);
			if(attachmentTable($table) && in_array($table,$cfg['db_stores'],true)) return array("db",$table);
			return false;
		}
		if(strpos($src,"fs#")===0) {
			$folder=trim(substr($src,3),"/");
			if($folder==="") $folder="attachments";
			if(in_array($folder,$cfg['folders'],true) && preg_match('/^[A-Za-z0-9_\-]+(\/[A-Za-z0-9_\-]+)*$/',$folder)) {
				return array("fs",$folder);
			}
			return false;
		}
		return false;
	}

	//Absolute folder for uploads, always inside the app's user media folder.
	function attachmentBaseDir() {
		$base=APPROOT.APPS_USERDATA_FOLDER;
		if(!is_dir($base)) @mkdir($base,0750,true);
		$real=realpath($base);
		return $real===false?false:rtrim($real,"/\\");
	}

	//True when $columns on $table may be written (from the allow-list).
	function attachmentTargetAllowed($table,$idCol,$column,$cfg) {
		return attachmentTable($table) && attachmentTable($idCol) && attachmentTable($column) &&
			isset($cfg['targets'][$table]) && is_array($cfg['targets'][$table]) && in_array($column,$cfg['targets'][$table],true);
	}

	/*
	 * Deletes one attachment (the file or the stored row) and removes its link from the record.
	 * Returns an array of errors (empty on success).
	 */
	function deleteAttachments() {
		$error=array();
		$cfg=attachmentConfig();

		if(!attachmentUserLoggedIn()) {
			return array("Error:Access"=>"Please log in to continue.");
		}

		$src=isset($_POST['src'])?$_POST['src']:"";
		$forTable=isset($_POST['forTable'])?$_POST['forTable']:"";
		$forIDCol=isset($_POST['forIDCol'])?$_POST['forIDCol']:"id";
		$forIDVal=isset($_POST['forIDVal'])?$_POST['forIDVal']:"";
		$targetCol=isset($_POST['name'])?$_POST['name']:"";
		if(!isset($_POST['path']) || !is_string($_POST['path']) || strlen($_POST['path'])==0) {
			return array("Error:FilePath"=>"FilePath Not Found.");
		}
		$path=$_POST['path'];

		$store=attachmentStore($src,$cfg);
		if(!$store) {
			return array("Error:StorageType"=>"StorageType Not Supported.");
		}

		if($store[0]==="fs") {
			//Only plain relative paths made of safe characters, with no ".." segments
			if(!preg_match('/^[A-Za-z0-9_\-.]+(\/[A-Za-z0-9_\-.]+)*$/',$path) || strpos($path,"..")!==false) {
				return array("Error:FilePath"=>"FilePath Not Valid.");
			}
			$base=attachmentBaseDir();
			if($base===false) return array("Error:PhysicalDelete"=>"Target File Failed To Delete.");
			$target=realpath($base."/".$path);
			//Must exist, be a file, and lie inside the allowed folder of the user media folder
			$folderRoot=realpath($base."/".$store[1]);
			if($target!==false) {
				if($folderRoot===false || strpos($target,$folderRoot.DIRECTORY_SEPARATOR)!==0 || !is_file($target)) {
					return array("Error:FilePath"=>"FilePath Not Valid.");
				}
				if(!@unlink($target)) {
					$error["Error:PhysicalDelete"]="Target File Failed To Delete.";
				}
			}
		} else {
			if(!ctype_digit($path)) {
				return array("Error:FilePath"=>"FilePath Not Valid.");
			}
			$stmt=new PreparedStatementBuilder(attachmentDb($cfg),false);
			$deleted=$stmt->delete($store[1])->where("id = ?",array((int)$path))->execute();
			if($deleted===false) {
				$error["Error:DataDelete"]="Source DBTable Failed To Update.";
			}
		}
		if(isset($error["Error:PhysicalDelete"]) || isset($error["Error:DataDelete"])) {
			return $error;
		}

		//Remove the link from the record that referenced it
		if(strlen($forTable)>0 && strlen($forIDVal)>0 && strlen($targetCol)>0) {
			if(!attachmentTargetAllowed($forTable,$forIDCol,$targetCol,$cfg)) {
				$error["Error:UpdateTarget"]="Target DBTable Is Not Allowed.";
				return $error;
			}
			$db=attachmentDb($cfg);
			$stmt=new PreparedStatementBuilder($db,false);
			$rows=$stmt->select($forTable,array($targetCol))->where("{$forIDCol} = ?",array($forIDVal))->limit(1)->execute();
			if(is_array($rows) && count($rows)>0) {
				$links=array_filter(explode(",",(string)$rows[0][$targetCol]),function($l) use ($path) {
						return $l!=="" && $l!==$path;
					});
				$stmt=new PreparedStatementBuilder($db,false);
				$ok=$stmt->update($forTable,array($targetCol=>implode(",",$links)))->where("{$forIDCol} = ?",array($forIDVal))->execute();
				if($ok===false) $error["Error:UpdateTarget"]="Target DBTable Failed To Update";
			} else {
				$error["Error:UpdateTarget"]="Target DBTable Failed To Update";
			}
		}
		return $error;
	}

	/*
	 * Saves every uploaded file in $_FILES and stores the resulting link(s) in the column named after the
	 * form field. Prints the script call expected by the legacy upload iframe: parent.uploadComplete(msg).
	 */
	function processAttachments() {
		$cfg=attachmentConfig();

		if(!attachmentUserLoggedIn()) {
			echo "<script>parent.uploadComplete('Please log in to continue.');</script>";
			return false;
		}
		if(!isset($_POST['forTable']) || !isset($_POST['forIDVal'])) {
			echo "<script>parent.uploadComplete('Error In File Attachments!');</script>";
			return false;
		}
		$forTable=$_POST['forTable'];
		$forIDVal=$_POST['forIDVal'];
		$forIDCol=isset($_POST['forIDCol'])?$_POST['forIDCol']:"id";

		$errors=array();
		$values=array();
		foreach($_FILES as $field=>$b) {
			if(!attachmentTargetAllowed($forTable,$forIDCol,$field,$cfg)) {
				$errors[$field]=array("Error"=>"Target Is Not Allowed.");
				continue;
			}
			$values[$field]=array();
			$src="";
			if(isset($_POST[$field])) {
				$src=is_array($_POST[$field])?(count($_POST[$field])>0?reset($_POST[$field]):""):$_POST[$field];
			}

			$files=array();
			if(is_array($b['name'])) {
				foreach($b['name'] as $c=>$d) {
					$files[]=array("name"=>$b['name'][$c],"type"=>$b['type'][$c],"tmp_name"=>$b['tmp_name'][$c],"error"=>$b['error'][$c],"size"=>$b['size'][$c],"src"=>$src);
				}
			} else {
				$b['src']=$src;
				$files[]=$b;
			}
			foreach($files as $i=>$file) {
				if(strlen($file['name'])==0 && $file['size']==0) continue;	//nothing chosen in this slot
				$lnk=moveFile($file);
				if(is_array($lnk)) {
					if(isset($lnk['Error'])) $errors[$field.".".$i]=$lnk;
				} else {
					$values[$field][]=$lnk;
				}
			}
		}

		$set=array();
		foreach($values as $field=>$links) {
			if(count($links)>0) $set[$field]=implode(",",$links);
		}
		if(count($set)>0) {
			$stmt=new PreparedStatementBuilder(attachmentDb($cfg),false);
			$ok=$stmt->update($forTable,$set)->where("{$forIDCol} = ?",array($forIDVal))->execute();
			if($ok===false) $errors["update"]=array("Error"=>"Failed To Link Attachments.");
		}

		$cnt=count($errors);
		$msg=($cnt>0)?"Failed To Attach {$cnt} Documents.":"";
		echo "<script>parent.uploadComplete(".json_encode($msg,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP).");</script>";
	}

	/*
	 * Stores one uploaded file. Returns the link (relative path for "fs#", row id for "db#"),
	 * array() when no file was sent, or array("Error"=>message).
	 */
	function moveFile($file) {
		if(strlen($file['name'])==0 && $file['size']==0 && strlen($file['tmp_name'])==0) {
			return array();
		}
		$cfg=attachmentConfig();

		$store=attachmentStore(isset($file['src'])?$file['src']:"",$cfg);
		if(!$store) {
			return array("Error"=>"StorageType Not Supported.");
		}
		if(!isset($file['error']) || $file['error']!==UPLOAD_ERR_OK) {
			return array("Error"=>"Upload Failed.");
		}

		$maxFileSize=function_exists("getConfig")?(int)getConfig("MAX_UPLOAD_FILE_SIZE"):0;
		if($maxFileSize<=0) $maxFileSize=16000000;
		if((int)$file['size']>$maxFileSize) {
			return array("Error"=>"File Size Is More Then Max.");
		}

		//Extension must be on the list and the real content type must match it
		$ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
		if(!in_array($ext,array_map("strtolower",$cfg['extensions']),true)) {
			return array("Error"=>"File Type Not Allowed.");
		}
		$check=new InputValidator(array("f"=>$file));
		if(!$check->validate(array("f"=>"mimes:".$ext))) {
			return array("Error"=>"File Type Not Allowed.");
		}

		$fname=pathinfo($file['name'],PATHINFO_FILENAME);
		$fname=substr(preg_replace('/[^A-Za-z0-9_\-]/','_',$fname),0,50);
		if($fname==="") $fname="file";

		if($store[0]==="fs") {
			$base=attachmentBaseDir();
			if($base===false) return array("Error"=>"Failed To Create TargetPath Folder.");
			$dir=$base."/".$store[1];
			if(!is_dir($dir) && !@mkdir($dir,0750,true)) {
				return array("Error"=>"Failed To Create TargetPath Folder.");
			}
			$realDir=realpath($dir);
			if($realDir===false || strpos($realDir.DIRECTORY_SEPARATOR,$base.DIRECTORY_SEPARATOR)!==0) {
				return array("Error"=>"Failed To Create TargetPath Folder.");
			}
			$newName=bin2hex(random_bytes(16))."-".$fname.".".$ext;
			if(attachmentMoveUploadedFile($file['tmp_name'],$realDir."/".$newName)) {
				return $store[1]."/".$newName;
			}
			return array("Error"=>"Failed To Move File To Destination.");
		}

		//Database storage
		$fileData=file_get_contents($file['tmp_name']);
		if($fileData===false) return array("Error"=>"Failed To Read File.");
		$finfo=function_exists("finfo_open")?finfo_open(FILEINFO_MIME_TYPE):false;
		$fileType=$finfo?finfo_file($finfo,$file['tmp_name']):"application/octet-stream";
		$finfo=null;

		$tags=isset($_POST['tags'])&&is_string($_POST['tags'])?$_POST['tags']:"";
		$remarks=isset($_POST['remarks'])&&is_string($_POST['remarks'])?$_POST['remarks']:"";
		$userid=isset($_SESSION['SESS_USER_ID'])?$_SESSION['SESS_USER_ID']:"";
		$date=date("Y-m-d");
		$storeTxt=!isset($_POST['TEXT_EXTRACTION']) || in_array(strtolower((string)$_POST['TEXT_EXTRACTION']),array("true","yes","1"),true);

		$db=attachmentDb($cfg);
		$stmt=new PreparedStatementBuilder($db,false);
		$ok=$stmt->insert($store[1],array(
				"datestamp"=>date("Y-m-d H:i:s"),
				"title"=>$fname,
				"txt_data"=>$storeTxt?getTextData($fileData,$fileType):"",
				"file_name"=>basename($file['name']),
				"file_data"=>$fileData,
				"file_type"=>$fileType,
				"file_size"=>(int)$file['size'],
				"remarks"=>$remarks,
				"tags"=>$tags,
				"meta"=>"",
				"site"=>defined("SITENAME")?SITENAME:"",
				"userid"=>$userid,
				"doc"=>$date,
				"doe"=>$date,
			))->execute();
		if($ok===false) {
			return array("Error"=>"Error In MySQL Query.");
		}
		return $stmt->lastInsertId();
	}

	//Text content of text files, for search (first 15000 characters).
	function getTextData($data,$type) {
		$txt="";
		if(strpos($type,"text")===0) $txt=substr($data,0,15000);
		$txt=str_replace("\"","`",$txt);
		return $txt;
	}
}
?>
