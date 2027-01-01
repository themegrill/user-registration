import React, { useEffect, useRef, useState } from "react";
import {
	AlertDialog,
	AlertDialogBody,
	AlertDialogContent,
	AlertDialogFooter,
	AlertDialogHeader,
	AlertDialogOverlay,
	Alert,
	AlertIcon,
	Badge,
	Box,
	Button,
	Code,
	Flex,
	Heading,
	IconButton,
	Modal,
	ModalCloseButton,
	ModalContent,
	ModalOverlay,
	Progress,
	Skeleton,
	Spinner,
	Text,
	Textarea,
	VStack,
	useDisclosure,
	useToast
} from "@chakra-ui/react";
import apiFetch from "@wordpress/api-fetch";
import { __, _n, sprintf } from "@wordpress/i18n";

const { security } = ur_templates_script;

const IDEAS = [
	[
		__("Event registration", "user-registration"),
		__(
			"A registration form for a two day conference with ticket type, guests and dietary needs",
			"user-registration"
		)
	],
	[
		__("Member sign-up", "user-registration"),
		__(
			"A member sign-up form with name, username, email, password and a short bio",
			"user-registration"
		)
	],
	[
		__("Membership application", "user-registration"),
		__(
			"A membership application with plan choice, reason for joining and agreement to terms",
			"user-registration"
		)
	],
	[
		__("Volunteer registration", "user-registration"),
		__(
			"A volunteer registration form with phone number, availability, skills and an emergency contact",
			"user-registration"
		)
	],
	[
		__("Student registration", "user-registration"),
		__(
			"A student registration form with name, email, password, date of birth and course choice",
			"user-registration"
		)
	]
];

const SparkIcon = ({ size = 30 }) => (
	<svg
		width={size}
		height={size}
		viewBox="0 0 24 24"
		fill="currentColor"
		aria-hidden="true"
	>
		<path d="M12 2l2.2 6.3L20.5 10l-6.3 2.2L12 18.5l-2.2-6.3L3.5 10l6.3-1.7z" />
		<path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z" />
	</svg>
);

const BUILD_STEPS = [
	__("Reading your request", "user-registration"),
	__("Choosing the fields", "user-registration"),
	__("Writing labels and choices", "user-registration"),
	__("Checking email and password", "user-registration"),
	__("Preparing your preview", "user-registration")
];

const CHANGE_STEPS = [
	__("Reading your change", "user-registration"),
	__("Updating the form", "user-registration"),
	__("Checking the fields", "user-registration"),
	__("Refreshing your preview", "user-registration")
];

const CODE_CHIP = {
	fontSize: "12px",
	bg: "#F3F4F8",
	color: "#3B3F5C",
	border: "1px solid #E3E5EE",
	borderRadius: "4px",
	px: "6px",
	py: "1px",
	whiteSpace: "nowrap"
};

const WorkingSteps = ({ steps, color = "#26262E", paused = false }) => {
	const [current, setCurrent] = useState(0);
	const pausedRef = useRef(paused);

	pausedRef.current = paused;

	useEffect(() => {
		const timer = setInterval(
			() =>
				!pausedRef.current &&
				setCurrent((value) => Math.min(value + 1, steps.length - 1)),
			2200
		);

		return () => clearInterval(timer);
	}, []);

	return (
		<Flex
			key={current}
			align="center"
			gap="10px"
			fontSize="13px"
			color={color}
			sx={{ animation: "urAiStep .3s ease" }}
		>
			{paused ? (
				<Box
					w="16px"
					h="16px"
					borderRadius="50%"
					border="2px solid #A7AAB5"
					flexShrink="0"
				/>
			) : (
				<Spinner
					size="xs"
					color="#475BB2"
					thickness="2px"
					flexShrink="0"
				/>
			)}
			{steps[current]}
			<style>
				{
					"@keyframes urAiStep{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}"
				}
			</style>
		</Flex>
	);
};

const AiGenerate = ({ asTile = true }) => {
	const { isOpen, onOpen, onClose } = useDisclosure();

	useEffect(() => {
		if (asTile) {
			return undefined;
		}

		window.addEventListener("ur-ai-generate-open", onOpen);

		return () => window.removeEventListener("ur-ai-generate-open", onOpen);
	}, [asTile]);
	const [prompt, setPrompt] = useState("");
	const [selected, setSelected] = useState([]);
	const [frameHeight, setFrameHeight] = useState(400);
	const frameRef = useRef(null);
	const promptRef = useRef(null);
	const [stage, setStage] = useState("empty");
	const [form, setForm] = useState(null);
	const [usage, setUsage] = useState(null);
	const [chat, setChat] = useState([]);
	const [basePrompt, setBasePrompt] = useState("");
	const [isCreating, setIsCreating] = useState(false);
	const [busy, setBusy] = useState(false);
	const [confirm, setConfirm] = useState(null);
	const [approval, setApproval] = useState(null);
	const [noticeIndex, setNoticeIndex] = useState(0);
	const [picked, setPicked] = useState([]);
	const [checking, setChecking] = useState(false);
	const [showSettings, setShowSettings] = useState(false);
	const cancelRef = useRef();
	const toast = useToast();

	const limitReached = usage && 0 >= usage.daily_remaining;

	const fail = (error) => {
		toast({
			title: __("Error", "user-registration"),
			description:
				error.message ||
				__(
					"The form could not be created. Please try again.",
					"user-registration"
				),
			status: "error",
			position: "bottom-right",
			duration: 5000,
			isClosable: true,
			variant: "subtle"
		});
	};

	const request = (path, data) =>
		apiFetch({
			path: "user-registration/v1/form-templates/" + path,
			method: "POST",
			body: JSON.stringify(data),
			headers: {
				"Content-Type": "application/json",
				"X-WP-Nonce": security
			}
		});

	const notices = form
		? [
				...((form.left_out || []).length
					? [
							{
								names: form.left_out,
								message: __(
									"left out because this site does not have it. These fields are Pro only and need a valid Pro license.",
									"user-registration"
								),
								url: (form.pro_link || {}).url,
								label: (form.pro_link || {}).label
							}
						]
					: []),
				...(form.notes || []).map((note) => ({
					title: note.title,
					message: note.message,
					url: note.url,
					label: note.label,
					docs: note.docs
				}))
			]
		: [];

	const focusFields = form
		? selected
				.map((index) => form.fields[index] && form.fields[index].label)
				.filter(Boolean)
		: [];
	const focusNames = focusFields.join(", ");

	const markSelected = () => {
		if (frameRef.current && frameRef.current.contentWindow) {
			frameRef.current.contentWindow.postMessage(
				{ type: "ur-ai-mark", indexes: selected },
				"*"
			);
		}
	};

	useEffect(markSelected, [selected, form]);

	useEffect(() => {
		setNoticeIndex(0);
		setPicked([]);
	}, [form]);

	const noticeAt = Math.min(noticeIndex, Math.max(notices.length - 1, 0));

	useEffect(() => {
		const onMessage = (event) => {
			const data = event.data || {};

			if (
				!frameRef.current ||
				event.source !== frameRef.current.contentWindow
			) {
				return;
			}

			if ("ur-ai-height" === data.type) {
				setFrameHeight(Math.max(200, data.height));
			} else if (
				"ur-ai-select" === data.type &&
				Array.isArray(data.indexes)
			) {
				setSelected(data.indexes);
				setTimeout(
					() => promptRef.current && promptRef.current.focus(),
					0
				);
			}
		};

		window.addEventListener("message", onMessage);

		return () => window.removeEventListener("message", onMessage);
	}, [form]);

	const finish = (response, text, isChange) => {
		const enabled = response.data.enabled || [];

		setForm(response.data.form);
		setUsage(response.data.usage);
		setChat((items) => [
			...items,
			{ role: "user", text, fields: isChange ? focusFields : [] },
			{
				role: "ai",
				text:
					(response.data.form.summary ||
						(isChange
							? __(
									"Done. The preview is updated.",
									"user-registration"
								)
							: __(
									"Here is your form. Ask for a change, or approve it.",
									"user-registration"
								))) +
					(enabled.length
						? " " +
							sprintf(
								__(
									"I turned on %s for you.",
									"user-registration"
								),
								enabled.join(", ")
							)
						: "")
			}
		]);
		setPrompt("");
		setSelected([]);
		setStage("ready");
	};

	const send = async (body, text, isChange) => {
		let response = await request("ai-generate", body);

		if (response.data.approve) {
			setApproval({ items: response.data.approve, body, text, isChange });
			return true;
		}

		if (response.data.resume) {
			response = await request("ai-generate", { ...body, resume: true });
		}

		finish(response, text, isChange);

		return false;
	};

	const recheck = async () => {
		setChecking(true);

		try {
			const response = await request("ai-recheck", {
				needs: form.needs || []
			});

			setForm((current) => ({
				...current,
				notes: response.data.notes,
				pro_link: response.data.pro_link,
				can_add: response.data.can_add
			}));
		} catch (error) {
			fail(error);
		}

		setChecking(false);
	};

	const handleGenerate = async (override) => {
		const text = ("string" === typeof override ? override : prompt).trim();
		const isChange = "ready" === stage;

		if (!text || busy || limitReached) {
			return;
		}

		setBusy(true);

		if ("empty" === stage) {
			setStage("working");
			setBasePrompt(text);
		}

		let waiting = false;

		setPrompt("");

		try {
			waiting = await send(
				isChange
					? {
							prompt: basePrompt,
							change: focusFields.length
								? sprintf(
										/* translators: %s: field labels */
										_n(
											"About the field %s: ",
											"About the fields %s: ",
											focusFields.length,
											"user-registration"
										),
										focusFields
											.map((label) => '"' + label + '"')
											.join(", ")
									) + text
								: text,
							form: { ...form, editor: undefined },
							history: chat
								.filter((item) => "user" === item.role)
								.slice(-3)
								.map((item) => item.text.slice(0, 300))
						}
					: { prompt: text },
				text,
				isChange
			);
		} catch (error) {
			fail(error);
			setPrompt(text);
			setStage(isChange ? "ready" : "empty");
		}

		if (!waiting) {
			setBusy(false);
		}
	};

	const handleApproval = async (choice) => {
		const { body, text, isChange } = approval;

		setApproval(null);
		setBusy(true);

		if (!isChange) {
			setStage("working");
		}

		try {
			let response = await request("ai-generate", {
				...body,
				resume: true,
				addons: choice
			});

			if (response.data.resume) {
				response = await request("ai-generate", {
					...body,
					resume: true
				});
			}

			finish(response, text, isChange);
		} catch (error) {
			fail(error);
			setStage(isChange ? "ready" : "empty");
		}

		setBusy(false);
	};

	const handleApprove = async () => {
		setIsCreating(true);

		try {
			const response = await request("ai-create", {
				form: { ...form, editor: undefined }
			});

			window.location.href = response.data.redirect;
		} catch (error) {
			fail(error);
			setIsCreating(false);
		}
	};

	const hasChanges = chat.filter((item) => "user" === item.role).length > 1;

	const requestClose = () => {
		if ("working" === stage || isCreating) {
			return;
		}

		if ("empty" === stage && !prompt.trim()) {
			onClose();
			return;
		}

		setConfirm("close");
	};

	const handleClose = () => {
		setConfirm(null);
		handleStartOver();
		onClose();
	};

	const handleStartOver = () => {
		setConfirm(null);
		setStage("empty");
		setForm(null);
		setPrompt("");
		setSelected([]);
		setApproval(null);
		setChat([]);
		setBasePrompt("");
	};

	const surprise = () =>
		setPrompt(IDEAS[Math.floor(Math.random() * IDEAS.length)][1]);

	const meterPercent = usage
		? Math.round((usage.daily_remaining / usage.daily_limit) * 100)
		: 100;

	return (
		<>
			{asTile && (
				<Box
					as="button"
					type="button"
					onClick={onOpen}
					display="flex"
					flexDirection="column"
					justifyContent="flex-start"
					alignItems="stretch"
					w="100%"
					h="100%"
					m={0}
					fontFamily="inherit"
					textAlign="left"
					borderWidth="2px"
					borderRadius="8px"
					borderColor="#F6F4FA"
					overflow="hidden"
					position="relative"
					bg="white"
					p={0}
					transition="all .3s"
					_hover={{
						boxShadow: "0px 5px 24px rgba(58, 34, 93, 0.12)",
						"& .ai-card-title": { color: "#475bb2" }
					}}
				>
					<Flex
						position="relative"
						flex="none"
						h="207px"
						bg="#ECECF6"
						borderRadius="4px 4px 0px 0px"
						align="center"
						justify="center"
					>
						<Flex
							w="60px"
							h="60px"
							borderRadius="50%"
							bg="#475BB2"
							color="white"
							align="center"
							justify="center"
						>
							<SparkIcon />
						</Flex>
						<Badge
							position="absolute"
							right="12px"
							bottom="12px"
							bg="#4BCE61"
							color="white"
							borderRadius="4px"
							fontSize="12px"
							p="2px 6px"
							textTransform="capitalize"
						>
							{__("New", "user-registration")}
						</Badge>
					</Flex>
					<VStack
						padding="8px 16px 16px 16px"
						gap="10px"
						align="stretch"
					>
						<Heading
							className="ai-card-title"
							fontWeight="500"
							fontSize="16px"
							margin="0px"
							lineHeight="22px"
						>
							{__("Generate with AI", "user-registration")}
						</Heading>
						<Text
							margin="0px"
							fontSize="14px"
							fontWeight="400"
							color="gray.600"
							lineHeight="25px"
						>
							{__(
								"Describe the form you need and AI builds it.",
								"user-registration"
							)}
						</Text>
					</VStack>
				</Box>
			)}

			<Modal
				isOpen={isOpen}
				onClose={requestClose}
				size="6xl"
				isCentered
				closeOnOverlayClick={false}
			>
				<ModalOverlay />
				<ModalContent
					borderRadius="8px"
					overflow="hidden"
					h="min(780px, calc(100vh - 110px))"
					maxW="2400px"
					w={{ base: "96vw", md: "calc(100vw - 260px)" }}
					ml={{ base: 0, md: "220px" }}
					sx={{
						"& *": {
							scrollbarWidth: "thin",
							scrollbarColor: "#C4C4C4 transparent"
						}
					}}
				>
					<ModalCloseButton top="12px" right="12px" zIndex="2" />
					<Flex h="100%">
						<Flex
							direction="column"
							flex="0 0 clamp(500px, 28vw, 660px)"
							borderRight="1px solid #e1e1e1"
							minH="0"
						>
							<Flex
								align="center"
								gap="10px"
								p="20px 24px 16px"
								borderBottom="1px solid #e1e1e1"
							>
								<Box
									color="#475BB2"
									flexShrink="0"
									lineHeight="0"
								>
									<svg
										width="20"
										height="20"
										viewBox="0 0 24 24"
										fill="currentColor"
										aria-hidden="true"
									>
										<path d="M12 2l2.2 6.3L20.5 10l-6.3 2.2L12 18.5l-2.2-6.3L3.5 10l6.3-1.7z" />
										<path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z" />
									</svg>
								</Box>
								<Text
									m="0"
									fontSize="16px"
									lineHeight="24px"
									fontWeight="600"
									color="#26262E"
								>
									{__(
										"Describe the form you need and AI builds it.",
										"user-registration"
									)}
								</Text>
							</Flex>

							<VStack
								flex="1"
								minH="0"
								overflowY="auto"
								align="stretch"
								p="18px 24px"
								spacing="12px"
							>
								{chat.map((item, index) => (
									<Box
										key={index}
										alignSelf={
											"user" === item.role
												? "flex-end"
												: "flex-start"
										}
										maxW="85%"
										p="10px 14px"
										borderRadius="10px"
										bg={
											"user" === item.role
												? "#475BB2"
												: "#ECECF6"
										}
										color={
											"user" === item.role
												? "white"
												: "#26262E"
										}
										fontSize="13px"
										lineHeight="1.45"
									>
										{item.fields &&
											item.fields.length > 0 && (
												<Text
													as="span"
													display="block"
													m="0 0 4px"
													fontSize="11px"
													color={
														"user" === item.role
															? "white !important"
															: "#6B6F87"
													}
													opacity={0.85}
												>
													{sprintf(
														_n(
															"Field: %s",
															"Fields: %s",
															item.fields.length,
															"user-registration"
														),
														item.fields.join(", ")
													)}
												</Text>
											)}
										{item.text}
									</Box>
								))}
								{busy && (
									<>
										{"working" === stage && (
											<Box
												alignSelf="flex-end"
												maxW="85%"
												p="10px 14px"
												borderRadius="10px"
												bg="#475BB2"
												color="white"
												fontSize="13px"
												lineHeight="1.45"
											>
												{basePrompt}
											</Box>
										)}
										<Box
											alignSelf="flex-start"
											minW="240px"
											p="12px 14px"
											borderRadius="10px"
											bg="#ECECF6"
										>
											<WorkingSteps
												steps={
													"working" === stage
														? BUILD_STEPS
														: CHANGE_STEPS
												}
												paused={!!approval}
											/>
										</Box>
									</>
								)}
								{approval && (
									<Box
										alignSelf="flex-start"
										maxW="85%"
										p="10px 14px"
										borderRadius="10px"
										bg="#ECECF6"
										color="#26262E"
										fontSize="13px"
										lineHeight="1.45"
									>
										<Text m="0 0 10px">
											{sprintf(
												__(
													"To add these fields, turn on: %s. Do you want to turn it on? If you skip, those fields are not added.",
													"user-registration"
												),
												approval.items.join(", ")
											)}
										</Text>
										<Flex gap="8px">
											<Button
												size="sm"
												bg="#475BB2"
												color="#FFFFFF"
												_hover={{ bg: "#4153A2" }}
												onClick={() =>
													handleApproval("enable")
												}
											>
												{__(
													"Turn on",
													"user-registration"
												)}
											</Button>
											<Button
												size="sm"
												variant="outline"
												color="#4D4D4D"
												bg="#FFFFFF"
												_hover={{
													color: "#4D4D4D",
													bg: "#EFEFEF"
												}}
												onClick={() =>
													handleApproval("skip")
												}
											>
												{__(
													"Skip",
													"user-registration"
												)}
											</Button>
										</Flex>
									</Box>
								)}
							</VStack>

							<Box
								p="14px 24px 18px"
								borderTop="1px solid #e1e1e1"
							>
								{usage && (
									<Flex
										align="center"
										justify="flex-end"
										gap="10px"
										mb="10px"
										fontSize="12px"
										color="#494D50"
									>
										<Text m="0">
											{__(
												"AI generations today",
												"user-registration"
											)}
										</Text>
										<Box w="64px">
											<Progress
												value={meterPercent}
												size="xs"
												borderRadius="999px"
												sx={{
													"& > div": {
														background:
															meterPercent <= 20
																? "#E53E3E"
																: "#475BB2"
													}
												}}
											/>
										</Box>
										<Text
											m="0"
											fontWeight="600"
											color="#26262E"
										>
											{sprintf(
												__(
													"%1$d of %2$d left",
													"user-registration"
												),
												usage.daily_remaining,
												usage.daily_limit
											)}
										</Text>
									</Flex>
								)}
								{form &&
									form.question &&
									form.question.text &&
									"working" !== stage && (
										<Alert
											status="warning"
											borderRadius="4px"
											alignItems="flex-start"
											fontSize="13px"
											p="10px 12px"
											mb="10px"
										>
											<AlertIcon
												boxSize="16px"
												mt="2px"
											/>
											<Box
												lineHeight="1.6"
												flex="1"
												minW="0"
											>
												{form.question.text}
												{(form.question.choices || [])
													.length > 0 && (
													<VStack
														align="stretch"
														spacing="4px"
														mt="8px"
														maxH="160px"
														overflowY="auto"
													>
														{form.question.choices.map(
															(name) => (
																<label
																	key={name}
																	style={{
																		display:
																			"flex",
																		alignItems:
																			"center",
																		gap: "8px",
																		cursor: "pointer"
																	}}
																>
																	<input
																		type="checkbox"
																		checked={picked.includes(
																			name
																		)}
																		disabled={
																			busy ||
																			limitReached
																		}
																		onChange={() =>
																			setPicked(
																				(
																					items
																				) =>
																					items.includes(
																						name
																					)
																						? items.filter(
																								(
																									item
																								) =>
																									item !==
																									name
																							)
																						: [
																								...items,
																								name
																							]
																			)
																		}
																	/>
																	{name}
																</label>
															)
														)}
													</VStack>
												)}
												<Flex
													gap="8px"
													wrap="wrap"
													mt="8px"
												>
													{(
														form.question.choices ||
														[]
													).length > 0 && (
														<Button
															size="xs"
															bg="#475BB2"
															color="#FFFFFF"
															_hover={{
																bg: "#4153A2"
															}}
															isDisabled={
																busy ||
																limitReached ||
																0 ===
																	picked.length
															}
															onClick={() =>
																handleGenerate(
																	sprintf(
																		form
																			.question
																			.template,
																		picked
																			.map(
																				(
																					name
																				) =>
																					'"' +
																					name +
																					'"'
																			)
																			.join(
																				", "
																			)
																	)
																)
															}
														>
															{
																form.question
																	.submit
															}
														</Button>
													)}
													{form.question.answers.map(
														(answer) => (
															<Button
																key={
																	answer.label
																}
																size="xs"
																variant="outline"
																color="#4D4D4D"
																bg="#FFFFFF"
																_hover={{
																	color: "#4D4D4D",
																	bg: "#EFEFEF"
																}}
																isDisabled={
																	busy ||
																	limitReached
																}
																onClick={() =>
																	handleGenerate(
																		answer.message
																	)
																}
															>
																{answer.label}
															</Button>
														)
													)}
												</Flex>
											</Box>
										</Alert>
									)}
								{form &&
									"working" !== stage &&
									((form.settings || []).length > 0 ||
										(form.settings_skipped || []).length >
											0) && (
										<Box
											border="1px solid #E1E1E1"
											borderRadius="4px"
											bg="#FFFFFF"
											fontSize="13px"
											p="8px 12px"
											mb="10px"
										>
											<Flex
												as="button"
												type="button"
												w="100%"
												align="center"
												justify="space-between"
												onClick={() =>
													setShowSettings(
														(value) => !value
													)
												}
												aria-expanded={showSettings}
											>
												<Text
													as="span"
													fontWeight="600"
													color="#383838"
												>
													{sprintf(
														__(
															"Settings applied (%d)",
															"user-registration"
														),
														(form.settings || [])
															.length
													)}
												</Text>
												<Text as="span" color="#475BB2">
													{showSettings
														? __(
																"Hide",
																"user-registration"
															)
														: __(
																"Show",
																"user-registration"
															)}
												</Text>
											</Flex>
											{showSettings && (
												<Box
													mt="6px"
													maxH="200px"
													overflowY="auto"
												>
													{(form.settings || []).map(
														(
															item,
															settingIndex
														) => (
															<Text
																key={
																	settingIndex
																}
																m="0"
																lineHeight="1.7"
																color="#4D4D4D"
															>
																<Text
																	as="span"
																	fontWeight="500"
																>
																	{item.label}
																</Text>
																{": " +
																	item.value}
															</Text>
														)
													)}
												</Box>
											)}
											{(form.settings_skipped || []).map(
												(message, skippedIndex) => (
													<Text
														key={
															"skipped" +
															skippedIndex
														}
														m="4px 0 0"
														lineHeight="1.6"
														color="#B45309"
													>
														{message}
													</Text>
												)
											)}
										</Box>
									)}
								{notices.length > 0 &&
									"working" !== stage &&
									(() => {
										const item = notices[noticeAt];

										return (
											<Alert
												status="warning"
												borderRadius="4px"
												alignItems="flex-start"
												fontSize="13px"
												p="10px 12px"
												mb="10px"
											>
												<AlertIcon
													boxSize="16px"
													mt="2px"
												/>
												<Box
													lineHeight="1.6"
													flex="1"
													minW="0"
												>
													{item.title && (
														<Text
															m="0 0 2px"
															fontWeight="600"
														>
															{item.title}
														</Text>
													)}
													{item.names &&
														item.names.map(
															(
																name,
																nameIndex
															) => (
																<React.Fragment
																	key={name}
																>
																	{nameIndex >
																		0 &&
																		" "}
																	<Code
																		{...CODE_CHIP}
																	>
																		{name}
																	</Code>
																</React.Fragment>
															)
														)}
													{item.names && " "}
													{item.message}
													{item.names &&
														form.can_add && (
															<>
																{" "}
																<Button
																	size="xs"
																	variant="outline"
																	color="#4D4D4D"
																	bg="#FFFFFF"
																	_hover={{
																		color: "#4D4D4D",
																		bg: "#EFEFEF"
																	}}
																	isDisabled={
																		busy ||
																		limitReached
																	}
																	onClick={() =>
																		handleGenerate(
																			sprintf(
																				__(
																					"Add the fields that were left out: %s",
																					"user-registration"
																				),
																				item.names.join(
																					", "
																				)
																			)
																		)
																	}
																>
																	{__(
																		"Add them now",
																		"user-registration"
																	)}
																</Button>
															</>
														)}
													{item.url && (
														<>
															{" "}
															<a
																href={item.url}
																target="_blank"
																rel="noreferrer"
																style={{
																	color: "#475BB2",
																	fontWeight: 600
																}}
															>
																{item.label}
															</a>
														</>
													)}
													{item.docs && (
														<>
															{" "}
															<a
																href={item.docs}
																target="_blank"
																rel="noreferrer"
																style={{
																	color: "#475BB2"
																}}
															>
																{__(
																	"Read the guide",
																	"user-registration"
																)}
															</a>
														</>
													)}
													<Flex
														align="center"
														gap="6px"
														mt="8px"
														wrap="wrap"
													>
														<Button
															size="xs"
															variant="outline"
															color="#4D4D4D"
															bg="#FFFFFF"
															_hover={{
																color: "#4D4D4D",
																bg: "#EFEFEF"
															}}
															isDisabled={
																busy || checking
															}
															isLoading={checking}
															onClick={recheck}
														>
															{__(
																"Check again",
																"user-registration"
															)}
														</Button>
														{notices.length > 1 && (
															<>
																<IconButton
																	size="xs"
																	variant="ghost"
																	aria-label={__(
																		"Previous notice",
																		"user-registration"
																	)}
																	isDisabled={
																		0 ===
																		noticeAt
																	}
																	onClick={() =>
																		setNoticeIndex(
																			noticeAt -
																				1
																		)
																	}
																	icon={
																		<svg
																			width="14"
																			height="14"
																			viewBox="0 0 16 16"
																			fill="none"
																			stroke="currentColor"
																			strokeWidth="1.8"
																			strokeLinecap="round"
																			strokeLinejoin="round"
																			aria-hidden="true"
																		>
																			<path d="M10 3L5 8l5 5" />
																		</svg>
																	}
																/>
																<Text
																	m="0"
																	fontSize="12px"
																	fontWeight="600"
																>
																	{sprintf(
																		__(
																			"%1$d of %2$d notices",
																			"user-registration"
																		),
																		noticeAt +
																			1,
																		notices.length
																	)}
																</Text>
																<IconButton
																	size="xs"
																	variant="ghost"
																	aria-label={__(
																		"Next notice",
																		"user-registration"
																	)}
																	isDisabled={
																		noticeAt >=
																		notices.length -
																			1
																	}
																	onClick={() =>
																		setNoticeIndex(
																			noticeAt +
																				1
																		)
																	}
																	icon={
																		<svg
																			width="14"
																			height="14"
																			viewBox="0 0 16 16"
																			fill="none"
																			stroke="currentColor"
																			strokeWidth="1.8"
																			strokeLinecap="round"
																			strokeLinejoin="round"
																			aria-hidden="true"
																		>
																			<path d="M6 3l5 5-5 5" />
																		</svg>
																	}
																/>
															</>
														)}
													</Flex>
												</Box>
											</Alert>
										);
									})()}
								{limitReached && (
									<Alert
										status="error"
										borderRadius="4px"
										fontSize="13px"
										mb="10px"
										p="10px 12px"
									>
										<AlertIcon boxSize="16px" />
										{__(
											"The limit for today is reached. Please try again tomorrow.",
											"user-registration"
										)}
									</Alert>
								)}
								{
									<Box
										position="relative"
										opacity={
											busy ||
											approval ||
											"working" === stage
												? 0.6
												: 1
										}
										pointerEvents={
											busy ||
											approval ||
											"working" === stage
												? "none"
												: "auto"
										}
									>
										{focusFields.length > 0 && (
											<Flex
												align="center"
												gap="6px"
												mb="8px"
												wrap="wrap"
											>
												{selected.map((index) =>
													form.fields[index] ? (
														<Badge
															key={index}
															bg="#EDEFFA"
															color="#2E44A1"
															borderRadius="999px"
															fontSize="12px"
															fontWeight="600"
															p="3px 6px 3px 10px"
															textTransform="none"
															display="inline-flex"
															alignItems="center"
															gap="6px"
														>
															{
																form.fields[
																	index
																].label
															}
															<Box
																as="button"
																type="button"
																aria-label={sprintf(
																	__(
																		"Remove %s",
																		"user-registration"
																	),
																	form.fields[
																		index
																	].label
																)}
																onClick={() =>
																	setSelected(
																		(
																			items
																		) =>
																			items.filter(
																				(
																					item
																				) =>
																					item !==
																					index
																			)
																	)
																}
																lineHeight="1"
															>
																&times;
															</Box>
														</Badge>
													) : null
												)}
											</Flex>
										)}
										<Box position="relative">
											<Textarea
												ref={promptRef}
												value={prompt}
												onChange={(event) =>
													setPrompt(
														event.target.value
													)
												}
												maxLength={1000}
												rows={"ready" === stage ? 2 : 4}
												resize="none"
												pr="56px"
												_focus={{
													borderColor: "#475BB2",
													outline: "none",
													boxShadow: "none"
												}}
												isDisabled={
													busy ||
													!!approval ||
													"working" === stage
												}
												aria-label={__(
													"Message",
													"user-registration"
												)}
												placeholder={
													"ready" === stage
														? focusFields.length
															? sprintf(
																	/* translators: %s: field labels */
																	__(
																		"What should change on %s?",
																		"user-registration"
																	),
																	focusNames
																)
															: __(
																	"Ask for a change, like: add a phone number",
																	"user-registration"
																)
														: __(
																"A registration form for a two day conference",
																"user-registration"
															)
												}
											/>
											<IconButton
												position="absolute"
												right="10px"
												bottom="10px"
												zIndex="1"
												size="sm"
												borderRadius="50%"
												bg="#475BB2"
												color="white"
												_hover={{ bg: "#4153A2" }}
												onClick={() => handleGenerate()}
												isLoading={
													busy && "ready" === stage
												}
												isDisabled={
													!prompt.trim() ||
													limitReached ||
													busy ||
													!!approval ||
													"working" === stage
												}
												aria-label={
													"ready" === stage
														? __(
																"Apply",
																"user-registration"
															)
														: __(
																"Generate",
																"user-registration"
															)
												}
												title={
													"ready" === stage
														? __(
																"Apply",
																"user-registration"
															)
														: __(
																"Generate",
																"user-registration"
															)
												}
												icon={
													<svg
														width="16"
														height="16"
														viewBox="0 0 16 16"
														fill="none"
														stroke="currentColor"
														strokeWidth="2"
														strokeLinecap="round"
														strokeLinejoin="round"
														aria-hidden="true"
													>
														<path d="M8 13V3M3.5 7.5L8 3l4.5 4.5" />
													</svg>
												}
											/>
										</Box>
										{"ready" === stage && (
											<Text
												m="6px 0 0"
												fontSize="12px"
												color="#6B6F87"
											>
												{focusFields.length
													? __(
															"The AI will only change the selected fields.",
															"user-registration"
														)
													: __(
															"No field selected, so the AI may change any part of the form.",
															"user-registration"
														)}
											</Text>
										)}
									</Box>
								}
							</Box>
						</Flex>

						<Flex direction="column" flex="1" minW="0" bg="#F0F0F1">
							{"empty" === stage && (
								<Flex
									flex="1"
									direction="column"
									align="center"
									justify="center"
									gap="10px"
									color="#8E98A2"
								>
									<Flex
										w="64px"
										h="64px"
										borderRadius="50%"
										bg="#E9EBF1"
										align="center"
										justify="center"
									>
										<svg
											width="28"
											height="28"
											viewBox="0 0 24 24"
											fill="none"
											stroke="#A7AAB5"
											strokeWidth="1.8"
											aria-hidden="true"
										>
											<rect
												x="4"
												y="3"
												width="16"
												height="18"
												rx="2"
											/>
											<path d="M8 8h8M8 12h8M8 16h5" />
										</svg>
									</Flex>
									<Text m="0" fontSize="14px">
										{__(
											"Your form preview appears here",
											"user-registration"
										)}
									</Text>
									<Box
										mt="28px"
										maxW="640px"
										textAlign="center"
									>
										<Text
											m="0 0 10px"
											fontSize="13px"
											fontWeight="600"
											color="#26262E"
										>
											{__(
												"Try one of these",
												"user-registration"
											)}
										</Text>
										<Flex
											wrap="wrap"
											justify="center"
											gap="8px"
										>
											{IDEAS.map(([title, text]) => (
												<Button
													key={title}
													size="sm"
													variant="outline"
													borderRadius="50px"
													color="#4D4D4D"
													bg="#FFFFFF"
													title={text}
													onClick={() =>
														setPrompt(text)
													}
													_hover={{
														color: "#4D4D4D",
														bg: "#EFEFEF"
													}}
												>
													{title}
												</Button>
											))}
											<Button
												size="sm"
												variant="outline"
												borderRadius="50px"
												color="#4D4D4D"
												bg="#FFFFFF"
												_hover={{
													color: "#4D4D4D",
													bg: "#EFEFEF"
												}}
												leftIcon={
													<SparkIcon size={14} />
												}
												onClick={surprise}
											>
												{__(
													"Surprise me",
													"user-registration"
												)}
											</Button>
										</Flex>
									</Box>
								</Flex>
							)}
							{"working" === stage && (
								<>
									<Flex
										align="center"
										gap="10px"
										p="14px 56px 14px 24px"
										bg="white"
										borderBottom="1px solid #e1e1e1"
									>
										<Skeleton h="16px" w="56px" />
										<Skeleton
											h="22px"
											w="92px"
											borderRadius="4px"
										/>
										<Flex ml="auto" gap="8px">
											<Skeleton
												h="32px"
												w="88px"
												borderRadius="4px"
											/>
											<Skeleton
												h="32px"
												w="170px"
												borderRadius="4px"
											/>
										</Flex>
									</Flex>
									<Box
										flex="1"
										minH="0"
										overflowY="hidden"
										p="24px"
										aria-busy="true"
										aria-label={__(
											"Building your form",
											"user-registration"
										)}
									>
										<Skeleton h="24px" w="26%" mb="14px" />
										<Box
											border="1px solid #e1e1e1"
											bg="#F6F6F6"
											p="30px 32px"
										>
											<Box
												bg="white"
												borderRadius="8px"
												p="48px 36px"
											>
												<Flex
													direction="column"
													gap="44px"
												>
													{[0, 1, 2, 3, 4].map(
														(row) => (
															<Flex
																key={row}
																gap="24px"
															>
																{(1 === row
																	? [0, 1]
																	: [0]
																).map((col) => (
																	<Box
																		key={
																			col
																		}
																		flex="1"
																	>
																		<Skeleton
																			h="14px"
																			w="22%"
																			mb="10px"
																		/>
																		<Skeleton
																			h={
																				3 ===
																				row
																					? "78px"
																					: "38px"
																			}
																		/>
																	</Box>
																))}
															</Flex>
														)
													)}
												</Flex>
											</Box>
										</Box>
									</Box>
								</>
							)}
							{"ready" === stage && form && (
								<>
									<Flex
										align="center"
										gap="10px"
										p="14px 56px 14px 24px"
										bg="white"
										borderBottom="1px solid #e1e1e1"
									>
										<Text
											m="0"
											fontSize="14px"
											fontWeight="600"
											color="#26262E"
										>
											{__("Preview", "user-registration")}
										</Text>
										<Badge
											bg="#EDEFFA"
											color="#475BB2"
											borderRadius="4px"
											fontSize="12px"
											fontWeight="500"
											p="2px 8px"
											textTransform="none"
										>
											{__(
												"Not saved yet",
												"user-registration"
											)}
										</Badge>
										<Flex ml="auto" gap="8px">
											<Button
												size="sm"
												variant="outline"
												color="#4D4D4D"
												bg="#FFFFFF"
												_hover={{
													color: "#4D4D4D",
													bg: "#EFEFEF"
												}}
												onClick={() =>
													hasChanges
														? setConfirm("reset")
														: handleStartOver()
												}
												isDisabled={isCreating || busy}
											>
												{__(
													"Start over",
													"user-registration"
												)}
											</Button>
											<Button
												size="sm"
												bg="#475BB2"
												color="white"
												_hover={{ bg: "#4153A2" }}
												onClick={handleApprove}
												isLoading={isCreating}
												isDisabled={busy}
											>
												{__(
													"Approve and create draft",
													"user-registration"
												)}
											</Button>
										</Flex>
									</Flex>
									<Box
										flex="1"
										minH="0"
										overflowY="auto"
										p="24px"
										opacity={busy ? 0.5 : 1}
										transition="opacity .2s"
									>
										<iframe
											ref={frameRef}
											title={__(
												"Form preview",
												"user-registration"
											)}
											srcDoc={form.editor}
											sandbox="allow-scripts allow-same-origin"
											onLoad={markSelected}
											style={{
												width: "100%",
												height: frameHeight + "px",
												border: "1px solid #e1e1e1",
												borderRadius: "4px",
												background: "#fff",
												display: "block",
												pointerEvents: busy
													? "none"
													: "auto"
											}}
										/>
									</Box>
								</>
							)}
						</Flex>
					</Flex>
				</ModalContent>
			</Modal>

			<AlertDialog
				isOpen={null !== confirm}
				leastDestructiveRef={cancelRef}
				onClose={() => setConfirm(null)}
				isCentered
			>
				<AlertDialogOverlay>
					<AlertDialogContent borderRadius="8px" padding="20px">
						<AlertDialogHeader
							padding="0px"
							fontSize="20px"
							lineHeight="28px"
							color="#26262E"
						>
							{"close" === confirm
								? __(
										"Close without creating?",
										"user-registration"
									)
								: __("Start over?", "user-registration")}
						</AlertDialogHeader>
						<AlertDialogBody padding="0px" marginTop="16px">
							{"close" === confirm
								? __(
										"Your preview and any changes will be lost. Are you sure you want to close?",
										"user-registration"
									)
								: __(
										"You will lose the changes you made to this form. Are you sure?",
										"user-registration"
									)}
							{form && (form.fields || []).length > 0 && (
								<Box
									mt="12px"
									p="10px 12px"
									bg="#F7F7F7"
									borderRadius="4px"
									fontSize="13px"
									lineHeight="1.6"
									color="#4D4D4D"
									maxH="180px"
									overflowY="auto"
								>
									<Text
										m="0"
										fontWeight="600"
										color="#383838"
									>
										{sprintf(
											__(
												"Fields (%d)",
												"user-registration"
											),
											form.fields.length
										)}
									</Text>
									<Text m="0 0 6px">
										{form.fields
											.map((field) => field.label)
											.filter(Boolean)
											.join(", ")}
									</Text>
									{(form.settings || []).length > 0 && (
										<>
											<Text
												m="0"
												fontWeight="600"
												color="#383838"
											>
												{sprintf(
													__(
														"Settings applied (%d)",
														"user-registration"
													),
													form.settings.length
												)}
											</Text>
											{form.settings.map(
												(item, itemIndex) => (
													<Text key={itemIndex} m="0">
														{item.label +
															": " +
															item.value}
													</Text>
												)
											)}
										</>
									)}
								</Box>
							)}
						</AlertDialogBody>
						<AlertDialogFooter
							padding="0px"
							marginTop="20px"
							gap="8px"
						>
							<Button
								ref={cancelRef}
								variant="ghost"
								border="1px solid #DFDFDF"
								onClick={() => setConfirm(null)}
							>
								{"close" === confirm
									? __("Keep editing", "user-registration")
									: __(
											"Keep my changes",
											"user-registration"
										)}
							</Button>
							<Button
								bg="#475BB2"
								color="#FFFFFF"
								_hover={{ bg: "#4153A2" }}
								onClick={
									"close" === confirm
										? handleClose
										: handleStartOver
								}
							>
								{"close" === confirm
									? __("Yes, close", "user-registration")
									: __(
											"Yes, start over",
											"user-registration"
										)}
							</Button>
						</AlertDialogFooter>
					</AlertDialogContent>
				</AlertDialogOverlay>
			</AlertDialog>
		</>
	);
};

export default AiGenerate;
