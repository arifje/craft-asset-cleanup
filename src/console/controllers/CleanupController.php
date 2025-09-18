<?php

namespace arjanbrinkman\craftassetcleanup\console\controllers;

use nystudio107\transcoder\Transcoder;

use Craft;
use craft\console\Controller;
use yii\console\ExitCode;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\Console;
use craft\services\Volumes;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\db\Query;
use craft\db\Table;

class CleanupController extends Controller
{
	public function actionIndex()
	{
		// Define relation check type: 1 = existing method, 2 = direct database query
		$relationCheckType = 2; // Change this to 1 to use the existing method
		$batchSize = 500; // Limit assets per batch
	
		// Step 1: Let the user select a volume
		$volumes = Craft::$app->volumes->getAllVolumes();
	
		// Show available volumes
		$this->stdout("Select a volume to scan for unused assets:\n\n");
		foreach ($volumes as $index => $volume) {
			$this->stdout("[{$index}] {$volume->name}\n");
		}
		$this->stdout("\n");
	
		// User selects volume
		$selection = $this->prompt('Enter the number of the volume you want to scan:', [
			'required' => true,
			'validator' => function ($input, &$error) use ($volumes) {
				if (!is_numeric($input) || !isset($volumes[$input])) {
					$error = 'Invalid selection.';
					return false;
				}
				return true;
			},
		]);
		$selectedVolume = $volumes[$selection];
		$selectedVolumeId = $selectedVolume->id;
	
		// Step 2: Collect assets in the selected volume
		$this->stdout("\nScanning volume: {$selectedVolume->name}...\n", Console::FG_YELLOW);
			
		$unusedAssets = [];
		$totalTranscoderVideoAssets = 0;
		$totalTranscoderThumbnailAssets = 0;
		$totalFileSize = 0; 
		$totalFileSizeTranscoderVideoAssets = 0;
		$totalFileSizeTranscoderThumbnailAssets = 0;
		$totalAssetsChecked = 0;
		$batch = 1;
	
		// Transcoded thumbnails: 
		// we have three formats created in the twig template in the past, so check all formats
		$thumbnailOptions = [
			[
				"width" => 800,
				"height" => 450,
				"timeInSecs" => 3
			],
			[
				"timeInSecs" => 1
			],
			[
				"timeInSecs" => 3
			],
		];
		
		// Count total assets
		//$totalAssets = Asset::find()->volumeId($selectedVolumeId)->status(null)->limit(500)->all();
		//$totalAssets = count($totalAssets);
		$totalAssets = Asset::find()->volumeId($selectedVolumeId)->status(null)->count();
		$totalBatches = ceil($totalAssets / $batchSize);
	
		while (true) {
			$this->stdout("Scanning batch {$batch} of {$totalBatches}...\n", Console::FG_BLUE);
	
			// Get assets in batches
			$assets = Asset::find()
				->volumeId($selectedVolumeId)
				->status(null)
				->limit($batchSize)
				->offset(($batch - 1) * $batchSize)
				->all();
	
			if (empty($assets)) {
				break; // No more assets to process
			}
	
			foreach ($assets as $asset) {
				$hasRelations = false;
	
				// Relation check (2 ways, we prefer 2 for now, fast)
				if ($relationCheckType === 1) {
					// Existing method: Use checkAssetRelations function
					$relations = $this->checkAssetRelations($asset);
					$hasRelations = $relations['hasParent'] || $relations['isAddedToEntry'] || $relations['isAddedToMatrix'];
				} elseif ($relationCheckType === 2) {
					// New method: Direct database query for relations
					$relations = (new Query())
						->select(['sourceId'])
						->from(Table::RELATIONS)
						->where(['targetId' => $asset->id])
						->exists();
					$hasRelations = $relations;
				}
	
				// Asset has no relation, so it's unused
				if (!$hasRelations) {
					$unusedAssets[] = $asset;
	
					// Asset filesize
					if ($asset->size) {
						$totalFileSize += $asset->size;
					}
	
					// Transcoded video
					$transcodedVideoPath = $this->getTranscoderVideoPath($asset);
					
					if (file_exists($transcodedVideoPath)) {
						$totalTranscoderVideoAssets++;
						
						$size = filesize($transcodedVideoPath);
						if($size) {
							$totalFileSizeTranscoderVideoAssets += $size;
						}
					}
				
					// Transcoded thumbnails	
					foreach($thumbnailOptions as $thumbnailOption) {
						$transcodedThumbnailPath = $this->getTranscoderThumbnailPath($asset, $thumbnailOption);
											
						if (file_exists($transcodedThumbnailPath)) {							
							$totalTranscoderThumbnailAssets++;
				
							$size = filesize($transcodedThumbnailPath);
							if($size) {
								$totalFileSizeTranscoderThumbnailAssets += $size;
							}
						}
					}
				}
			}
	
			$totalAssetsChecked += count($assets);
			$batch++;
	
			// Break if all assets are processed
			if ($totalAssetsChecked >= $totalAssets) {
				break;
			}
		}
	
		$totalUnusedAssets = count($unusedAssets);
		$totalFileSizeReadable = $this->formatBytes($totalFileSize);
		$totalFileSizeTranscoderVideoAssetsReadable = $this->formatBytes($totalFileSizeTranscoderVideoAssets);
		$totalFileSizeTranscoderThumbnailAssetsReadable = $this->formatBytes($totalFileSizeTranscoderThumbnailAssets);
		$totalFileSizeTranscoderFilesReadable = $this->formatBytes($totalFileSizeTranscoderVideoAssets += $totalFileSizeTranscoderThumbnailAssets);
		
		// Step 3: Display Summary and Confirm
		$this->stdout("\n=== Cleanup Summary ===\n", Console::FG_YELLOW);
		$this->stdout("Selected Volume: {$selectedVolume->name}\n", Console::FG_CYAN);

		$this->stdout("Total unused assets found: {$totalUnusedAssets}\n", Console::FG_CYAN);
		$this->stdout("Total unused Transcoder-generated videos found: {$totalTranscoderVideoAssets}\n", Console::FG_CYAN);
		$this->stdout("Total unused Transcoder-generated thumbnails found: {$totalTranscoderThumbnailAssets}\n", Console::FG_CYAN);

		$this->stdout("Total size of unused assets: {$totalFileSizeReadable}\n", Console::FG_CYAN);
		$this->stdout("Total size Transcoder-generated videos: {$totalFileSizeTranscoderVideoAssetsReadable}\n", Console::FG_CYAN);
		$this->stdout("Total size Transcoder-generated thumbnails: {$totalFileSizeTranscoderThumbnailAssetsReadable}\n", Console::FG_CYAN);
		
		$this->stdout("Total size of all Transcoder-generated files: {$totalFileSizeTranscoderFilesReadable}\n", Console::FG_CYAN);

		if ($totalUnusedAssets === 0) {
			$this->stdout("No unused assets found. Exiting.\n", Console::FG_GREEN);
			return ExitCode::OK;
		}
	
		if (!$this->confirm("Do you want to proceed with the cleanup?", true)) {
			$this->stdout("Cleanup aborted.\n", Console::FG_RED);
			return ExitCode::OK;
		}
	
		// Step 4: Ask for Test Mode
		$testMode = $this->confirm("Would you like to run in TEST MODE first? No files will be deleted.", true);
		$removeTranscoderVideos = false;
	
		if ($this->isTranscoderInstalled()) {
			$removeTranscoderVideos = $this->confirm("Would you like to remove Transcoder videos?", true);
		} else {
			$this->stdout("Transcoder plugin is not installed. Skipping Transcoder file removal.\n", Console::FG_YELLOW);
		}
	
		// Step 5: Clean up generated thumbnails too?
		$removeTranscoderThumbnails = $this->confirm("Would you like to remove Transcoder thumbnails?", true);
		
		// Step 6: Run Cleanup Process
		$deletedCount = 0;
		$failedDeletedCount = 0;	

		$totalFileSize = 0;
		$transcoderVideoTotalSize = 0;
		$transcoderThumbnailTotalSize = 0;

		$transcoderDeletedVideoCount = 0;
		$transcoderDeletedThumbnailCount = 0;

		$transcoderFailedVideoCount = 0;
		$transcoderFailedThumbnailCount = 0;
		
		// Loop through all unused assets
		foreach ($unusedAssets as $asset) {
			
			// Test mode, no files or assets will be deleted
			if ($testMode) {
				
				$deletedCount++;
				
				// Calculate total file size
				if ($asset->size) {
					$totalFileSize += $asset->size;
				}
				
				// Asset
				$this->stdout("[TEST MODE] Asset #{$asset->id} would be deleted: {$asset->url}\n", Console::FG_CYAN);
	
				// Transcoder video
				if ($removeTranscoderVideos) {				
					$transcodedVideoAssetPath = $this->getTranscoderVideoPath($asset);
					
					if($transcodedVideoAssetPath && file_exists($transcodedVideoAssetPath)) {
						$transcoderDeletedVideoCount++;
						$this->stdout("[TEST MODE] Transcoder video #{$asset->id} would be deleted: {$transcodedVideoAssetPath}\n", Console::FG_YELLOW);
					}
					
					// Update filesize
					$size = filesize($transcodedVideoAssetPath);
					if($size) {
						$transcoderVideoTotalSize += $size;	
					}				
				}
				
				// Transcoder thumbnail
				if($removeTranscoderThumbnails) {
					
					foreach($thumbnailOptions as $thumbnailOption) {
						$transcodedThumbnailAssetPath = $this->getTranscoderThumbnailPath($asset, $thumbnailOption);
											
						if (file_exists($transcodedThumbnailAssetPath)) {							
							$transcoderDeletedThumbnailCount++;
					
							// Update filesize
							$size = filesize($transcodedThumbnailAssetPath);
							if($size) {
								$transcoderThumbnailTotalSize += $size;	
							}	
							
							$this->stdout("[TEST MODE] Transcoder thumbnail #{$asset->id} would be deleted: {$transcodedThumbnailAssetPath}\n", Console::FG_YELLOW);
						}
					}
				}
				
				continue;
			}
			
			// Delete: element
			// Calculate total file size
			if ($asset->size) {
				$totalFileSize += $asset->size;
			}
			
			// Delete asset element
			if (Craft::$app->elements->deleteElement($asset)) {
				$deletedCount++;				
				$this->stdout("Deleted asset #{$asset->id}: {$asset->url}\n", Console::FG_GREEN);
			} else {
				$this->stderr("Error deleting asset #{$asset->id}: {$asset->url}\n", Console::FG_RED);
				throw new \RuntimeException("Asset deletion failed for ID {$asset->id}.");
			}
			
			// Check if Transcoder is installed
			if($this->isTranscoderInstalled()) {
				
				// Delete Transcoder videos
				if ($removeTranscoderVideos) {					
						
					$transcodedVideoAssetPath = $this->getTranscoderVideoPath($asset);
							
					// Update file size	
					if(file_exists($transcodedVideoAssetPath)) {					
						$size = filesize($transcodedVideoAssetPath);
						if($size !== false) {
							$transcoderVideoTotalSize += $size;	
						}	
						
						// Delete the file										
						if (FileHelper::unlink($transcodedVideoAssetPath)) {
							$transcoderDeletedVideoCount++;						
							$this->stdout("Deleted Transcoder video of asset #{$asset->id}: {$transcodedVideoAssetPath}\n", Console::FG_GREEN);
						} else {
							$transcoderFailedVideoCount++;
							$this->stdout("Error deleting Transcoder video of asset #{$asset->id}: {$transcodedVideoAssetPath}\n", Console::FG_RED);
						}
					}
				}
				
				// Delete Transcoder thumbnail
				if($removeTranscoderThumbnails) {
					
					foreach($thumbnailOptions as $thumbnailOption) {
						
						$transcodedThumbnailAssetPath = $this->getTranscoderThumbnailPath($asset, $thumbnailOption);
										
						// Update file size	
						if(file_exists($transcodedThumbnailAssetPath)) {
							$size = filesize($transcodedThumbnailAssetPath);
							if($size !== false) {
								$transcoderThumbnailTotalSize += $size;	
							}						
													
							if (FileHelper::unlink($transcodedThumbnailAssetPath)) {
								$transcoderDeletedThumbnailCount++;
								$this->stdout("Deleted Transcoder thumbnail of asset #{$asset->id}: {$transcodedThumbnailAssetPath}\n", Console::FG_GREEN);
							} else {
								$transcoderFailedThumbnailCount++;
								$this->stdout("Error deleting Transcoder thumbnail for asset #{$asset->id}: {$transcodedThumbnailAssetPath}\n", Console::FG_RED);
							}	
						}	
					}
				}
			}
		}
		
		// Calculate total size of cleanup
		$totalSizDeleted = $totalFileSize += $transcoderVideoTotalSize += $transcoderThumbnailTotalSize;
		
		$this->stdout("\nCleanup completed. {$deletedCount} assets were deleted.\n", Console::FG_YELLOW);

		$this->stdout("Assets successfully deleted: {$deletedCount}\n", Console::FG_GREEN);
		$this->stdout("Assets total size deleted: " . $this->formatBytes($totalFileSize) . "\n", Console::FG_GREEN);
		$this->stdout("Assets failed to delete: {$failedDeletedCount}\n", Console::FG_RED);

		$this->stdout("Transcoder videos deleted: {$transcoderDeletedVideoCount}\n", Console::FG_GREEN);
		$this->stdout("Transcoder failed to delete videos: {$transcoderFailedVideoCount}\n", Console::FG_RED);
		$this->stdout("Transcoder total size deleted: " . $this->formatBytes($transcoderVideoTotalSize) . "\n", Console::FG_GREEN);

		$this->stdout("Transcoder thumbnails deleted: {$transcoderDeletedThumbnailCount}\n", Console::FG_GREEN);
		$this->stdout("Transcoder failed to delete thumbnails: {$transcoderFailedThumbnailCount}\n", Console::FG_RED);
		$this->stdout("Transcoder total size thumbnails deleted: " . $this->formatBytes($transcoderThumbnailTotalSize) . "\n", Console::FG_GREEN);		

		$this->stdout("Total cleaned up: " . $this->formatBytes($totalSizDeleted) . "\n", Console::FG_CYAN);		
			
		return ExitCode::OK;
	}
	
	private function getFileSize($assetPath): int
	{
		if (file_exists($assetPath)) {
			return filesize($path);
		} else {
			return 0;
		}
	}
	
	/**
	 * Converts bytes into a human-readable format (KB, MB, GB, etc.)
	 *
	 * @param int $bytes
	 * @param int $precision
	 * @return string
	 */
	private function formatBytes(int $bytes, int $precision = 2): string
	{
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$factor = floor((strlen((string) $bytes) - 1) / 3);
		return sprintf("%.{$precision}f", $bytes / pow(1024, $factor)) . ' ' . $units[$factor];
	}

	private function checkAssetRelations($asset)
	{
		if (!$asset instanceof \craft\elements\Asset) {
			return [
				'hasParent' => null,
				'isAddedToEntry' => null,
				'isAddedToMatrix' => null,
			];
		}

		$hasParent = $asset->getParent() !== null;

		$isAddedToEntry = \craft\elements\Entry::find()
			->relatedTo($asset)
			->exists();

		$isAddedToMatrix = null;
		if (class_exists(\craft\elements\MatrixBlock::class)) {
			$isAddedToMatrix = \craft\elements\MatrixBlock::find()
				->relatedTo($asset)
				->exists();
		}

		return [
			'hasParent' => $hasParent,
			'isAddedToEntry' => $isAddedToEntry,
			'isAddedToMatrix' => $isAddedToMatrix
		];
	}

	private function isTranscoderInstalled(): bool
	{
		return class_exists('\nystudio107\transcoder\Transcoder');
	}

	private function getTranscoderVideoPath(Asset $asset): ?string
	{
		if (!$this->isTranscoderInstalled()) {
			return null;
		}
		
		$transcoder = Transcoder::$plugin->transcode;
		$transcoderSettings = Transcoder::$plugin->getSettings();
			
		// Subfolder
		if ($transcoderSettings['createSubfolders']) {
			$subfolder = $asset->folderPath;
		} 
		
		// Dest path (local, required so we can delete the files)
		$destVideoPath = $transcoderSettings['transcoderPaths']['video'] . $subfolder ?? $transcoderSettings['transcoderPaths']['default'];
		$destVideoPath = App::parseEnv($destVideoPath);
				
		// Then we get the full URL of the encoded video
		if($asset->mimeType == "video/mp4") {
			$encodedUrl = $transcoder->getVideoUrl(
				$asset, 
				[], 
				false // do not trigger encoding 
			);
		} 
		
		if($encodedUrl) {
			// Strip the filename from the end
			$fileName = $this->getFileName($encodedUrl);
			
			// Prepend the path
			$finalEncodedPath = $destVideoPath .= $fileName;
			
			return $finalEncodedPath;
		}
		
		return null;
	}
	
	private function getTranscoderThumbnailPath(Asset $asset, array $thumbnailOptions): ?string
	{
		if (!$this->isTranscoderInstalled()) {
			return null;
		}
		
		$transcoder = Transcoder::$plugin->transcode;
		$transcoderSettings = Transcoder::$plugin->getSettings();
		$hasSubfolder = false;
		$subfolder = '';
				
		// Then we get the full URL of the encoded video
		if($asset->mimeType == "video/mp4") {
			
			// First, try to pass an asset object, this will also take sub folders into account
			// But because of a bug, we also have to check without subfolders
			if($transcoderSettings['createSubfolders']) {
				$encodedUrl = $transcoder->getVideoThumbnailUrl(
					$asset, 
					$thumbnailOptions, 
					false // do not trigger encoding, important!
				);
											
				if($encodedUrl != "") {
					$hasSubfolder = true;
				}
			}
			
			// Try without subfolder
			if($transcoderSettings['createSubfolders'] && $encodedUrl == "") {
				$encodedUrl = $transcoder->getVideoThumbnailUrl(
					$asset->url, 
					$thumbnailOptions, 
					false // do not trigger encoding, important!
				);				
			}
		} 
				
		if($encodedUrl) {
			// Strip the filename from the end
			$fileName = $this->getFileName($encodedUrl);
			
			// Subfolder
			if($hasSubfolder) {
				$subfolder = $asset->folderPath;
			} 
			
			// Local dest path 
			$destPath = $transcoderSettings['transcoderPaths']['thumbnail'] . $subfolder ?? $transcoderSettings['transcoderPaths']['default'];
			$destPath = App::parseEnv($destPath);
				
			// Final path to video
			$finalEncodedPath = $destPath .= $fileName;
			
			return $finalEncodedPath;
		}
		
		return null;
	}
	
	function getFilename(string $url): ?string
	{
		$parsedUrl = parse_url($url);
	
		if (!isset($parsedUrl['path'])) {
			return null;
		}
	
		return basename($parsedUrl['path']);
	}

	public function actionCheckRelations(int $assetId)
	{
		// Find the asset
		$asset = Asset::find()->id($assetId)->status(null)->one();
	
		if (!$asset) {
			$this->stdout("Asset with ID {$assetId} not found.\n", Console::FG_RED);
			return ExitCode::DATAERR;
		}
	
		$this->stdout("\nChecking relations for Asset ID: {$assetId} ({$asset->title})\n", Console::FG_YELLOW);
		
		// Method 1: Using checkAssetRelations
		$this->stdout("\nUsing checkAssetRelations method:\n", Console::FG_CYAN);
		$relations = $this->checkAssetRelations($asset);
		$this->stdout("Has Parent: " . ($relations['hasParent'] ? 'Yes' : 'No') . "\n");
		$this->stdout("Is Added to Entry: " . ($relations['isAddedToEntry'] ? 'Yes' : 'No') . "\n");
		$this->stdout("Is Added to Matrix: " . ($relations['isAddedToMatrix'] ? 'Yes' : 'No') . "\n");
	
		// Determine if checkAssetRelations found any relations
		$hasRelationsMethod1 = $relations['hasParent'] || $relations['isAddedToEntry'] || $relations['isAddedToMatrix'];
	
		// Method 2: Using direct Query
		$this->stdout("\nUsing direct database Query method:\n", Console::FG_CYAN);
		$relationsQuery = (new Query())
			->select(['sourceId'])
			->from(Table::RELATIONS)
			->where(['targetId' => $assetId])
			->column();
	
		if (!empty($relationsQuery)) {
			$this->stdout("Relations found: " . implode(', ', $relationsQuery) . "\n");
			$hasRelationsMethod2 = true;
		} else {
			$this->stdout("No relations found.\n");
			$hasRelationsMethod2 = false;
		}
	
		// Compare results
		$this->stdout("\n=== Comparison ===\n", Console::FG_YELLOW);
		if ($hasRelationsMethod1 === $hasRelationsMethod2) {
			$this->stdout("Both methods return the same result.\n", Console::FG_GREEN);
		} else {
			$this->stdout("Discrepancy detected between methods!\n", Console::FG_RED);
			$this->stdout("checkAssetRelations says: " . ($hasRelationsMethod1 ? "Related" : "Not Related") . "\n", Console::FG_CYAN);
			$this->stdout("Query method says: " . ($hasRelationsMethod2 ? "Related" : "Not Related") . "\n", Console::FG_CYAN);
		}
	
		return ExitCode::OK;
	}

}
