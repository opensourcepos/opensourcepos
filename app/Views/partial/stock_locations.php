<?php
/**
 * @var array $stock_locations
 */
?>

<span class="d-flex justify-content-start add_stock_location">
    <button type="button" class="btn btn-outline-success mb-3"><i class="bi bi-plus-lg"></i>&nbsp;Add location</button> <!-- TODO-BS5 translate -->
</span>

<?php
$i = 0;

foreach ($stock_locations as $location => $locationData) {
    $locationId = $locationData['location_id'];
    $locationName = $locationData['location_name'];
    ++$i;
?>

<div class="col-12 col-lg-6 <?= $locationData['deleted'] ? 'd-none' : '' ?>">
    <label for="stock_location_<?= $i ?>" class="form-label"><?= lang('Config.stock_location') . " $i"; ?></label>
    <div class="input-group mb-3">
        <span class="input-group-text"><?= $locationId ?>.</span>
        <input type="text" class="form-control stock_location valid_chars" name="stock_location<?= $locationId ?>" id="stock_location<?= $locationId ?>" value="<?= $locationName ?>" required <?= $locationData['deleted'] ? 'disabled' : '' ?>>
        <button type="button" class="btn btn-outline-danger remove_stock_location"><i class="bi bi-x-lg"></i></button>
    </div>
</div>

<?php } ?>
