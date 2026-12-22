<?php

defined( 'ABSPATH' ) || exit;

$default = '' === $config['default'] ? '0.00' : $config['default'];
$money   = static function ( string $amount ): string {
	$sign = str_starts_with( $amount, '-' ) ? '-' : ( '0.00' === $amount ? '' : '+' );
	return $sign . '$' . ltrim( $amount, '-' );
};
$summary = array();
foreach ( $config['states'] as $code => $amount ) {
	$summary[] = $code . ' ' . $money( $amount );
}
?>
<section data-single="<?php echo esc_attr__( 'state customized', 'ffl-bridge-for-woocommerce' ); ?>" data-plural="<?php echo esc_attr__( 'states customized', 'ffl-bridge-for-woocommerce' ); ?>" class="ffl-card" id="ffl-pricing" aria-labelledby="ffl-pricing-title">
	<header class="ffl-pricing-head">
		<div>
			<h2 id="ffl-pricing-title"><?php echo esc_html__( 'State price adjustments', 'ffl-bridge-for-woocommerce' ); ?></h2>
			<p><?php echo esc_html__( 'Use the receiving dealer’s state, or the shopper’s shipping state until a dealer is selected. Only orders requiring an FFL qualify.', 'ffl-bridge-for-woocommerce' ); ?></p>
		</div>
		<label class="ffl-switch"><input role="switch" type="checkbox" name="ffl_bridge_state_pricing[enabled]" value="yes" <?php checked( $config['enabled'], 'yes' ); ?>> <strong><?php echo esc_html__( 'Enable state price adjustments', 'ffl-bridge-for-woocommerce' ); ?></strong></label>
	</header>
	<div class="ffl-controls">
		<div class="ffl-options">
			<label><?php echo esc_html__( 'Frequency', 'ffl-bridge-for-woocommerce' ); ?>
				<select name="ffl_bridge_state_pricing[mode]">
					<option value="per_order" <?php selected( $config['mode'], 'per_order' ); ?>><?php echo esc_html__( 'Once per order', 'ffl-bridge-for-woocommerce' ); ?></option>
					<option value="per_ffl_item" <?php selected( $config['mode'], 'per_ffl_item' ); ?>><?php echo esc_html__( 'Per FFL item', 'ffl-bridge-for-woocommerce' ); ?></option>
				</select>
				<span><?php echo esc_html__( 'Per item counts each unit requiring an FFL.', 'ffl-bridge-for-woocommerce' ); ?></span>
			</label>
			<label><?php echo esc_html__( 'Default adjustment ($)', 'ffl-bridge-for-woocommerce' ); ?>
				<input id="ffl-default" type="text" name="ffl_bridge_state_pricing[default]" placeholder="0.00" value="<?php echo esc_attr( $config['default'] ); ?>">
				<span><?php echo esc_html__( 'Use a minus sign for a discount.', 'ffl-bridge-for-woocommerce' ); ?></span>
			</label>
			<div>
				<label><?php echo esc_html__( 'Fee label', 'ffl-bridge-for-woocommerce' ); ?>
					<input type="text" maxlength="60" name="ffl_bridge_state_pricing[label]" value="<?php echo esc_attr( $config['label'] ); ?>">
				</label>
				<label><input type="checkbox" name="ffl_bridge_state_pricing[taxable]" value="yes" <?php checked( $config['taxable'], 'yes' ); ?>> <?php echo esc_html__( 'Taxable', 'ffl-bridge-for-woocommerce' ); ?></label>
			</div>
		</div>
		<div class="ffl-summary">
			<strong aria-live="polite"><?php echo esc_html( count( $summary ) . ' ' . ( 1 === count( $summary ) ? __( 'state customized', 'ffl-bridge-for-woocommerce' ) : __( 'states customized', 'ffl-bridge-for-woocommerce' ) ) . ( $summary ? ' · ' . implode( ', ', $summary ) : '' ) ); ?></strong>
			<button type="button" class="button" hidden><?php echo esc_html__( 'Clear all custom states', 'ffl-bridge-for-woocommerce' ); ?></button>
		</div>
		<label class="ffl-search" hidden><?php echo esc_html__( 'Find a state', 'ffl-bridge-for-woocommerce' ); ?>
			<input type="search" placeholder="<?php echo esc_attr__( 'State name or code', 'ffl-bridge-for-woocommerce' ); ?>">
		</label>
		<p class="ffl-empty" role="status" hidden><?php echo esc_html__( 'No states match your search.', 'ffl-bridge-for-woocommerce' ); ?></p>
		<div class="ffl-states">
			<?php foreach ( $states as $code => $name ) : ?>
				<?php $custom = isset( $config['states'][ $code ] ); ?>
				<div class="ffl-state<?php echo $custom ? ' is-custom' : ''; ?>" data-code="<?php echo esc_attr( $code ); ?>">
					<label for="ffl-price-<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name . ' (' . $code . ')' ); ?></label>
					<span class="ffl-badge" <?php echo $custom ? '' : 'hidden'; ?>><?php echo esc_html__( 'Custom', 'ffl-bridge-for-woocommerce' ); ?></span>
					<input type="text" id="ffl-price-<?php echo esc_attr( $code ); ?>" name="ffl_bridge_state_pricing[states][<?php echo esc_attr( $code ); ?>]" placeholder="<?php echo esc_attr( $default ); ?>" value="<?php echo esc_attr( $config['states'][ $code ] ?? '' ); ?>">
					<output for="ffl-price-<?php echo esc_attr( $code ); ?>" aria-live="off"><?php echo esc_html( $money( $config['states'][ $code ] ?? $default ) ); ?></output>
					<button class="button-link" type="button" hidden aria-label="<?php echo esc_attr( $name . ' — ' . __( 'Reset to default', 'ffl-bridge-for-woocommerce' ) ); ?>"><?php echo esc_html__( 'Reset to default', 'ffl-bridge-for-woocommerce' ); ?></button>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
</section>
