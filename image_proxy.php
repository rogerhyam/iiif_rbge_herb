<?php

require_once('config.php');

$barcode = $_GET['barcode'];
$image_props = get_image_properties($barcode); // gets the details about the image from the Zoomify server

//print_r($image_props);

// the size is the actual dimensions of the image to be returned
$size = explode(',', $_GET['size']);
list($size_w, $size_h) = $size;

// the region of the original is specified at the scale of the whole image
// We are either asked for an x/y/w/h region or possibly 'full'
if($_GET['region'] == 'full'){
	
	// if it is full then we only support returning images of 2 sizes
	// small = tile 0 of the stack
	// big = the stored jpg

	// get the top layer and return that tile if they are 
	// asking for the right size.
	$zlayer = $image_props['zoomify_layers'][0];
	if(
		($zlayer['width'] == $size_w && $zlayer['height'] == $size_h) // size of the small specified file
		|| 
		($size_w == 100 && !$size_h) // default 100 px small (they get the standard small size)
		|| 
		($size_w == 300 && !$size_h) // default 300 px small for GBIF?
		){
		return_full_image($barcode, 'small', $image_props);
	}elseif(
		($image_props['static_images'][0]->image_pixel_width_i == $size_w && $image_props['static_images'][0]->image_pixel_height_i == $size_h) // they ask for the largest size
		|| 
		($size_w == 1600 && !$size_h) // default large (they get the standard large one stored)
		){
		return_full_image($barcode, 'big', $image_props);
	}else{
		// got to here so they are not asking for a image size we understand.
		if(!headers_sent()){
			http_response_code(400);
			echo "Sorry: We can only handle full image requests of specific sizes for this resource:";
			echo "<ul>";
			echo "<li>{$zlayer['width']},{$zlayer['height']} (Shorthand: 100,)</li>";
			echo "<li>{$image_props['static_images'][0]->image_pixel_width_i},{$image_props['static_images'][0]->image_pixel_height_i} (Shorthand: 1600,)</li>";
			echo "</ul>";
		}
	}
	

	
	exit;
	
}else{
	$region = explode(',', $_GET['region']);
	list($region_x, $region_y, $region_w, $region_h) = $region;
}

// the scale factor is a whole number because we have specified 
// we only support scaling by different factors
// it can only be 0,1,2,4,8,16,32,64 - does it do 64?
$scale_factor = $region_w/$size_w;
$scale_factor = get_closest($scale_factor, array(1,2,4,8,16,32));

// openseadragon can ask for images that are less than a pixel high (it specifies a width but not a height)
// if it does this we tell it not to be so stupid
if($region_w / $scale_factor < 1 or $region_h / $scale_factor < 1){
		http_response_code(400);
		echo "Sorry: Can't handle requests for images less than 1 pixel in height or width";
		exit;
}

	
// zoomify works the other way around. Layer 0 tiles are lowest magnification (highest scale factor)
// get the closest zoomify layer 
$zoomify_layer = array_search($scale_factor, array_reverse($image_props['layers']));
$zoomify_layer++; // why do I need this?


// which zoomify column and row are we looking at?
// work out the size of the image at this zoom level
$zoomify_col = round(($region_x / $scale_factor) / 256);
$zoomify_row = round(($region_y / $scale_factor) / 256);


// we can get the magnification by comaring the width of the region with the width of the size asked for 
$tile_group = get_tile_group($image_props['zoomify_layers'], $zoomify_layer, $zoomify_col, $zoomify_row);

// example $uri = "http://data.rbge.org.uk/search/herbarium/scripts/getzoom3.php?path=$barcode.zip;file:/ImageProperties.xml&noCacheSfx=1544716865761";
$url = "$image_url/TileGroup$tile_group/$zoomify_layer-$zoomify_col-$zoomify_row.jpg";

//$url = "http://data.rbge.org.uk/search/herbarium/scripts/getzoom3.php?path=E00664331.zip;file:/TileGroup0/1-0-1.jpg";
//echo $url;
//exit;

$opts = array(
		'ssl' => array(
			'verify_peer'   => false
		)
);
header('Content-Type: image/jpeg');
readfile($uri, false, stream_context_create($opts));

/* ------------------------------------ */

function get_closest($search, $arr) {
   $closest = null;
   foreach ($arr as $item) {
      if ($closest === null || abs($search - $closest) > abs($item - $search)) {
         $closest = $item;
      }
   }
   return $closest;
}


function return_full_image($barcode, $size, $image_props){

	global $image_url;

	if($size == 'small'){
		// for small images we return the 
		// tile 0 ownly
		$layers = $image_props['zoomify_layers'];
		$layer = $layers[0];
		$uri = "$image_url/TileGroup0/0-0-0.jpg";

	}else{
		// we return the big image we have stored
		$uri = $image_props['static_images'][0]->url_ni;
	}

	// we need a stream context the ignores the certificates
	$opts = array(
		    'ssl' => array(
        		'verify_peer'   => false
			)
    );
	header('Content-Type: image/jpeg');
	readfile($uri, false, stream_context_create($opts));
	
}

function get_full_image($level, $image_props){
	
	global $image_url;
	
	/*
		We now only return two sizes of full impage
		- level 0 (the top most tile of the tile stack)
		- maximum (the stored jpeg)

	*/

	$layers = $image_props['zoomify_layers'];



	$layer = $layers[$level];

	$rows = new Imagick();
	for ($i=0; $i < $layer['rows']; $i++) {
	
		$row = new Imagick();
	
		for ($j=0; $j < $layer['cols']; $j++) {		
			//$tile_group = get_tile_group($layers, $level, $j, $i);
			$uri = "$image_url/TileGroup0/$level-$j-$i.jpg";
			try{
				$row->addImage(new Imagick($uri));
			}catch(Exception $e){
				echo 'Caught exception: ',  $e->getMessage(), "\n";
				echo "Trying to add image $uri\n";
			}
			
		}
	
		// stitch the row into a single image
		$row->resetIterator();
	
		// add it to the rows
		$rows->addImage($row->appendImages(false));
	
	}

	$rows->resetIterator();
	$combined = $rows->appendImages(true); // append them vertically
	$combined->setImageFormat("jpg");
	
	return $combined;
}
	
?>