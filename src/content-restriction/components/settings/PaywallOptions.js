import React, { useEffect, useRef } from "react";
import { __ } from "@wordpress/i18n";

export const DEFAULT_PAYWALL = {
	style: "card",
	preview_paragraphs: 3,
	meter_limit: 0,
	meter_period: "month",
	meter_audience: "members"
};

// The rule editor styles inputs and selects at 100% width, so these rows set their own sizes.
const numberStyle = { width: "80px", flex: "0 0 80px" };
const textStyle = { whiteSpace: "nowrap" };
const selectStyle = { width: "140px", flex: "0 0 140px", paddingRight: "32px" };

const Label = ({ text, tip }) => (
	<label className="urcr-label-container ur-col-4">
		<span className="urcr-target-content-label">{text}</span>
		<span className="user-registration-help-tip" data-tip={tip} />
	</label>
);

const RadioGroup = ({ name, options, value, onChange }) => (
	<div className="urcr-checkbox-radio-group">
		{options.map((option) => (
			<label
				key={option.value}
				className={`urcr-checkbox-radio-option ${
					value === option.value ? "is-checked" : ""
				}`}
			>
				<input
					type="radio"
					name={name}
					value={option.value}
					checked={value === option.value}
					onChange={() => onChange(option.value)}
					className="urcr-checkbox-radio-input"
				/>
				<span className="urcr-checkbox-radio-label">
					{option.label}
				</span>
			</label>
		))}
	</div>
);

const PaywallOptions = ({ rule, paywall, onPaywallChange }) => {
	const wrapRef = useRef(null);
	const update = (key, value) =>
		onPaywallChange({ ...paywall, [key]: value });

	// Rows appear and disappear with the display style, so tooltips are set up again each time.
	useEffect(() => {
		const $ = window.jQuery;
		if (!$ || !$.fn.tooltipster || !wrapRef.current) {
			return;
		}
		$(wrapRef.current)
			.find(".user-registration-help-tip:not(.tooltipstered)")
			.tooltipster({
				theme: "tooltipster-borderless",
				maxWidth: 300,
				position: "bottom",
				contentAsHTML: true,
				functionInit: (instance, helper) =>
					instance.content($(helper.origin).attr("data-tip"))
			});
	}, [paywall.style, paywall.meter_limit > 0]);

	const styles = [
		{ value: "card", label: __("Message card only", "user-registration") },
		{
			value: "preview",
			label: __("Preview with fade", "user-registration")
		}
	];

	const audiences = [
		{ value: "members", label: __("Logged-in users", "user-registration") },
		{ value: "everyone", label: __("Everyone", "user-registration") }
	];

	return (
		<div ref={wrapRef}>
			<div className="urcr-label-input-pair urcr-rule-action ur-align-items-center ur-form-group">
				<Label
					text={__("Display Style", "user-registration")}
					tip={__(
						"Show only the message card, or show the start of the post fading into the message card, like a paywall.",
						"user-registration"
					)}
				/>
				<div className="urcr-input-container">
					<RadioGroup
						name={`paywall-style-${rule.id}`}
						options={styles}
						value={paywall.style}
						onChange={(value) => update("style", value)}
					/>
				</div>
			</div>

			{paywall.style === "preview" && (
				<div className="urcr-label-input-pair urcr-rule-action ur-align-items-center ur-form-group">
					<Label
						text={__("Preview Length", "user-registration")}
						tip={__(
							"How many paragraphs or blocks of the post to show before it fades out.",
							"user-registration"
						)}
					/>
					<div className="urcr-input-container">
						<div className="urcr-period-input-group">
							<input
								type="number"
								className="urcr-period-number"
								style={numberStyle}
								min="1"
								max="20"
								value={paywall.preview_paragraphs}
								onChange={(e) =>
									update(
										"preview_paragraphs",
										Math.max(
											1,
											parseInt(e.target.value, 10) || 1
										)
									)
								}
							/>
							<span style={textStyle}>
								{__("paragraphs", "user-registration")}
							</span>
						</div>
					</div>
				</div>
			)}

			<div className="urcr-label-input-pair urcr-rule-action ur-align-items-center ur-form-group">
				<Label
					text={__("Free Reads", "user-registration")}
					tip={__(
						"Visitors can read this many restricted posts in full before the restriction shows. 0 turns it off.",
						"user-registration"
					)}
				/>
				<div className="urcr-input-container">
					<div className="urcr-period-input-group">
						<input
							type="number"
							className="urcr-period-number"
							style={numberStyle}
							min="0"
							value={paywall.meter_limit}
							onChange={(e) =>
								update(
									"meter_limit",
									Math.max(
										0,
										parseInt(e.target.value, 10) || 0
									)
								)
							}
						/>
						<span style={textStyle}>
							{__("posts per", "user-registration")}
						</span>
						<select
							className="urcr-period-select"
							style={selectStyle}
							value={paywall.meter_period}
							onChange={(e) =>
								update("meter_period", e.target.value)
							}
						>
							<option value="day">
								{__("day", "user-registration")}
							</option>
							<option value="week">
								{__("week", "user-registration")}
							</option>
							<option value="month">
								{__("month", "user-registration")}
							</option>
						</select>
					</div>
				</div>
			</div>

			{paywall.meter_limit > 0 && (
				<div className="urcr-label-input-pair urcr-rule-action ur-align-items-center ur-form-group">
					<Label
						text={__("Free Reads For", "user-registration")}
						tip={__(
							"Logged-in users: free reads count on their account and guests always see the restriction. Everyone: guests are counted with a browser cookie, which scrapers and private windows get around.",
							"user-registration"
						)}
					/>
					<div className="urcr-input-container">
						<RadioGroup
							name={`paywall-audience-${rule.id}`}
							options={audiences}
							value={paywall.meter_audience}
							onChange={(value) =>
								update("meter_audience", value)
							}
						/>
					</div>
				</div>
			)}
		</div>
	);
};

export default PaywallOptions;
