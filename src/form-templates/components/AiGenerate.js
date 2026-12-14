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
	Spinner,
	Text,
	Textarea,
	VStack,
	useDisclosure,
	useToast
} from "@chakra-ui/react";
import apiFetch from "@wordpress/api-fetch";
import { __, sprintf } from "@wordpress/i18n";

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

const fieldHint = (field) => {
	if (field.placeholder) {
		return field.placeholder;
	}

	return (
		{
			user_email: "name@example.com",
			user_url: "https://",
			phone: "+1 555 0100",
			file: __("Choose a file", "user-registration"),
			profile_picture: __("Choose a picture", "user-registration"),
			signature: __("Sign here", "user-registration"),
			timepicker: __("Pick a time", "user-registration"),
			select2: __("Choose one", "user-registration"),
			multi_select2: __("Choose one or more", "user-registration"),
			select: __("Choose one", "user-registration"),
			country: __("Select a country...", "user-registration"),
			date: __("Pick a date", "user-registration")
		}[field.type] || ""
	);
};

const OPERATORS = {
	is: __("is", "user-registration"),
	is_not: __("is not", "user-registration"),
	contains: __("contains", "user-registration"),
	empty: __("is empty", "user-registration"),
	not_empty: __("is not empty", "user-registration"),
	greater_than: __("is more than", "user-registration"),
	less_than: __("is less than", "user-registration")
};

const conditionText = (condition) => {
	const joiner =
		"any" === condition.match
			? __(" or ", "user-registration")
			: __(" and ", "user-registration");
	const rules = condition.rules
		.map((rule) =>
			[rule.field, OPERATORS[rule.operator], rule.value]
				.filter(Boolean)
				.join(" ")
		)
		.join(joiner);

	return sprintf(
		"hide" === condition.action
			? __("Hidden when %s", "user-registration")
			: __("Shown only when %s", "user-registration"),
		rules
	);
};

const ConditionTag = ({ condition }) =>
	condition ? (
		<Badge colorScheme="orange" borderRadius="4px" fontSize="12px" p="2px 6px" mt="6px" textTransform="none" whiteSpace="normal">
			{conditionText(condition)}
		</Badge>
	) : null;

const PreviewField = ({ field, selected, onSelect, onAsk }) => (
	<Box
		position="relative"
		cursor="pointer"
		p="8px"
		m="-8px"
		borderRadius="4px"
		border="1px solid"
		borderColor={selected ? "#475BB2" : "transparent"}
		bg={selected ? "#F4F6FC" : "transparent"}
		transition="all .15s"
		_hover={{ borderColor: selected ? "#475BB2" : "#DFDFDF" }}
		onClick={onSelect}
	>
		<PreviewFieldBody field={field} />
		{selected && (
			<Button
				size="xs"
				position="absolute"
				top="-14px"
				right="8px"
				bg="#475BB2"
				color="#FFFFFF"
				_hover={{ bg: "#4153A2" }}
				borderRadius="50px"
				onClick={(event) => {
					event.stopPropagation();
					onAsk();
				}}
			>
				{__("Add to chat", "user-registration")}
			</Button>
		)}
	</Box>
);

const PreviewFieldBody = ({ field }) => {
	const choices = ["radio", "checkbox"].includes(field.type) && field.options;
	const isHeading = "section_title" === field.type;
	const isMembership = "membership" === field.type;
	const isConsent = "privacy_policy" === field.type;

	if (isMembership) {
		const plans =
			field.plans && field.plans.length
				? field.plans
				: [__("Your membership plans appear here", "user-registration")];

		return (
			<Box>
				<Text mb="6px" fontSize="14px" fontWeight="600" color="#26262E">
					{field.label}
				</Text>
				<VStack align="stretch" spacing="8px">
					{plans.map((plan) => (
						<Flex key={plan} align="center" gap="10px" p="10px 12px" border="1px solid #DFDFDF" borderRadius="4px" bg="white" fontSize="14px">
							<Box w="16px" h="16px" border="1px solid #DFDFDF" borderRadius="50%" />
							{plan}
						</Flex>
					))}
				</VStack>
			</Box>
		);
	}

	if (isHeading) {
		return (
			<Text
				m="0"
				pb="6px"
				fontSize="16px"
				fontWeight="600"
				color="#26262E"
				borderBottom="1px solid #e1e1e1"
			>
				{field.label}
			</Text>
		);
	}

	return (
		<Box>
			<Text mb="6px" fontSize="14px" fontWeight="600" color="#26262E">
				{field.label}
				{field.required ? " *" : ""}
			</Text>
			<ConditionTag condition={field.condition} />
			{choices ? (
				<VStack align="stretch" spacing="6px">
					{field.options.map((option) => (
						<Flex key={option} align="center" gap="10px" fontSize="14px">
							<Box
								w="16px"
								h="16px"
								border="1px solid #DFDFDF"
								borderRadius={"radio" === field.type ? "50%" : "3px"}
							/>
							{option}
						</Flex>
					))}
				</VStack>
			) : isConsent ? (
				<Flex align="center" gap="10px" fontSize="13px" color="#8E98A2">
					<Box w="16px" h="16px" border="1px solid #DFDFDF" borderRadius="3px" />
					{field.description}
				</Flex>
			) : (
				<Box
					p="9px 12px"
					border="1px solid #DFDFDF"
					borderRadius="4px"
					bg="white"
					fontSize="13px"
					color="#8E98A2"
					minH={"textarea" === field.type ? "70px" : "38px"}
				>
					{fieldHint(field)}
				</Box>
			)}
		</Box>
	);
};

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

const WorkingSteps = ({ steps, color = "#26262E" }) => {
	const [current, setCurrent] = useState(0);

	useEffect(() => {
		const timer = setInterval(
			() => setCurrent((value) => Math.min(value + 1, steps.length - 1)),
			2200
		);

		return () => clearInterval(timer);
	}, []);

	return (
		<VStack align="stretch" spacing="8px">
			{steps.map((step, index) => (
				<Flex key={step} align="center" gap="10px" fontSize="13px" color={index > current ? "#A7AAB5" : color}>
					{index < current ? (
						<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true">
							<circle cx="8" cy="8" r="8" fill="#4BCE61" />
							<path d="M4.5 8.2l2.3 2.3 4.7-4.8" fill="none" stroke="#fff" strokeWidth="1.8" />
						</svg>
					) : index === current ? (
						<Spinner size="xs" color="#475BB2" thickness="2px" />
					) : (
						<Box w="16px" h="16px" borderRadius="50%" border="2px solid #e1e1e1" />
					)}
					{step}
				</Flex>
			))}
		</VStack>
	);
};

const AiGenerate = () => {
	const { isOpen, onOpen, onClose } = useDisclosure();
	const [prompt, setPrompt] = useState("");
	const [selectedField, setSelectedField] = useState(null);
	const [focusField, setFocusField] = useState(null);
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

	const finish = (response, text, isChange) => {
		const enabled = response.data.enabled || [];

		setForm(response.data.form);
		setUsage(response.data.usage);
		setChat((items) => [
			...items,
			{ role: "user", text, field: isChange ? focusField : null },
			{
				role: "ai",
				text:
					(response.data.form.summary ||
						(isChange
							? __("Done. The preview is updated.", "user-registration")
							: __(
									"Here is your form. Ask for a change, or approve it.",
									"user-registration"
							  ))) +
					(enabled.length
						? " " +
						  sprintf(
								__("I turned on %s for you.", "user-registration"),
								enabled.join(", ")
						  )
						: "")
			}
		]);
		setPrompt("");
		setFocusField(null);
		setSelectedField(null);
		setStage("ready");
	};

	const send = async (body, text, isChange) => {
		let response = await request("ai-generate", body);

		if (response.data.approve) {
			setApproval({ items: response.data.approve, body, text, isChange });
			setStage(isChange ? "ready" : "empty");
			return;
		}

		if (response.data.resume) {
			response = await request("ai-generate", { ...body, resume: true });
		}

		finish(response, text, isChange);
	};

	const handleGenerate = async () => {
		const text = prompt.trim();
		const isChange = "ready" === stage;

		if (!text || busy || limitReached) {
			return;
		}

		setBusy(true);

		if ("empty" === stage) {
			setStage("working");
			setBasePrompt(text);
		}

		try {
			await send(
				isChange
					? {
							prompt: basePrompt,
							change: focusField
								? sprintf(
										/* translators: %s: field label */
										__("About the field \"%s\": ", "user-registration"),
										focusField
								  ) + text
								: text,
							form
					  }
					: { prompt: text },
				text,
				isChange
			);
		} catch (error) {
			fail(error);
			setStage(isChange ? "ready" : "empty");
		}

		setBusy(false);
	};

	const handleApproval = async (choice) => {
		const { body, text, isChange } = approval;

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
				response = await request("ai-generate", { ...body, resume: true });
			}

			setApproval(null);
			finish(response, text, isChange);
		} catch (error) {
			setApproval(null);
			fail(error);
			setStage(isChange ? "ready" : "empty");
		}

		setBusy(false);
	};

	const handleApprove = async () => {
		setIsCreating(true);

		try {
			const response = await request("ai-create", { form });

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
		setFocusField(null);
		setSelectedField(null);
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
				<VStack padding="8px 16px 16px 16px" gap="10px" align="stretch">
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

			<Modal isOpen={isOpen} onClose={requestClose} size="6xl" isCentered closeOnOverlayClick={false}>
				<ModalOverlay />
				<ModalContent borderRadius="8px" overflow="hidden" h="min(780px, calc(100vh - 110px))" maxW="1360px" w={{ base: "96vw", md: "calc(100vw - 260px)" }} ml={{ base: 0, md: "220px" }}>
					<ModalCloseButton top="12px" right="12px" zIndex="2" />
					<Flex h="100%">
						<Flex
							direction="column"
							flex="0 0 500px"
							borderRight="1px solid #e1e1e1"
							minH="0"
						>
							<Box p="22px 24px 14px" borderBottom="1px solid #e1e1e1">
								<Text m="0" fontSize="20px" lineHeight="28px" fontWeight="600" color="#26262E">
									{__("Generate with AI", "user-registration")}
								</Text>
								<Text mt="4px" mb="0" fontSize="13px" color="gray.600">
									{__("Describe the form you need.", "user-registration")}
								</Text>
							</Box>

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
										alignSelf={"user" === item.role ? "flex-end" : "flex-start"}
										maxW="85%"
										p="10px 14px"
										borderRadius="10px"
										bg={"user" === item.role ? "#475BB2" : "#ECECF6"}
										color={"user" === item.role ? "white" : "#26262E"}
										fontSize="13px"
										lineHeight="1.45"
									>
										{item.field && (
											<Text m="0 0 4px" fontSize="11px" opacity={0.8}>
												{sprintf(__("Field: %s", "user-registration"), item.field)}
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
												steps={"working" === stage ? BUILD_STEPS : CHANGE_STEPS}
											/>
										</Box>
									</>
								)}
							</VStack>

							<Box p="14px 24px 18px" borderTop="1px solid #e1e1e1">
								{notices.length > 0 && "working" !== stage && (
									<VStack align="stretch" spacing="8px" maxH="170px" overflowY="auto" mb="10px">
										{notices.map((item, index) => (
											<Alert key={index} status="warning" borderRadius="4px" alignItems="flex-start" fontSize="13px" p="10px 12px">
												<AlertIcon boxSize="16px" mt="2px" />
												<Box lineHeight="1.45">
													{item.title && <Text m="0 0 2px" fontWeight="600">{item.title}</Text>}
													{item.names &&
														item.names.map((name, nameIndex) => (
															<React.Fragment key={name}>
																{nameIndex > 0 && ", "}
																<Code fontSize="12px">{name}</Code>
															</React.Fragment>
														))}
													{item.names && ": "}
													{item.message}
													{item.url && (
														<>
															{" "}
															<a href={item.url} target="_blank" rel="noreferrer" style={{ color: "#475BB2", fontWeight: 600 }}>
																{item.label}
															</a>
														</>
													)}
													{item.docs && (
														<>
															{" "}
															<a href={item.docs} target="_blank" rel="noreferrer" style={{ color: "#475BB2" }}>
																{__("Read the guide", "user-registration")}
															</a>
														</>
													)}
												</Box>
											</Alert>
										))}
									</VStack>
								)}
								{approval && !busy && (
									<Alert status="info" borderRadius="4px" alignItems="flex-start" fontSize="13px" mb="10px" p="10px 12px">
										<AlertIcon boxSize="16px" mt="2px" />
										<Box lineHeight="1.45">
											<Text m="0 0 8px">
												{sprintf(
													__("To add these fields, turn on: %s. Do you want to turn it on? If you skip, those fields are not added.", "user-registration"),
													approval.items.join(", ")
												)}
											</Text>
											<Flex gap="8px">
												<Button size="sm" bg="#475BB2" color="#FFFFFF" _hover={{ bg: "#4153A2" }} onClick={() => handleApproval("enable")}>
													{__("Turn on", "user-registration")}
												</Button>
												<Button size="sm" variant="outline" color="#4D4D4D" bg="#FFFFFF" _hover={{ color: "#4D4D4D", bg: "#EFEFEF" }} onClick={() => handleApproval("skip")}>
													{__("Skip", "user-registration")}
												</Button>
											</Flex>
										</Box>
									</Alert>
								)}
								{limitReached && (
									<Alert status="error" borderRadius="4px" fontSize="13px" mb="10px" p="10px 12px">
										<AlertIcon boxSize="16px" />
										{__(
											"The limit for today is reached. Please try again tomorrow.",
											"user-registration"
										)}
									</Alert>
								)}
								{"working" !== stage && !approval && (
									<Box position="relative">
										{focusField && (
											<Flex align="center" gap="6px" mb="8px">
												<Badge colorScheme="blue" borderRadius="4px" fontSize="12px" p="2px 6px" textTransform="none" display="inline-flex" alignItems="center" gap="6px">
													{sprintf(__("Field: %s", "user-registration"), focusField)}
													<Box as="button" type="button" aria-label={__("Remove", "user-registration")} onClick={() => setFocusField(null)} lineHeight="1">
														&times;
													</Box>
												</Badge>
											</Flex>
										)}
										<Textarea
											ref={promptRef}
											value={prompt}
											onChange={(event) => setPrompt(event.target.value)}
											maxLength={1000}
											rows={"ready" === stage ? 2 : 4}
											resize="none"
											pr="56px"
											_focus={{ borderColor: "#475BB2", outline: "none", boxShadow: "none" }}
											aria-label={__("Message", "user-registration")}
											placeholder={
												"ready" === stage
													? __(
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
											onClick={handleGenerate}
											isLoading={busy && "ready" === stage}
											isDisabled={!prompt.trim() || limitReached || busy}
											aria-label={
												"ready" === stage
													? __("Apply", "user-registration")
													: __("Generate", "user-registration")
											}
											title={
												"ready" === stage
													? __("Apply", "user-registration")
													: __("Generate", "user-registration")
											}
											icon={
												<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
													<path d="M8 13V3M3.5 7.5L8 3l4.5 4.5" />
												</svg>
											}
										/>
									</Box>
								)}
								{usage && (
									<Box mt="12px">
										<Flex justify="space-between" mb="6px" fontSize="12px" color="#494D50">
											<Text m="0" fontWeight="600">
												{__("AI generations today", "user-registration")}
											</Text>
											<Text m="0">
												{sprintf(
													__("%1$d of %2$d left", "user-registration"),
													usage.daily_remaining,
													usage.daily_limit
												)}
											</Text>
										</Flex>
										<Progress
											value={meterPercent}
											size="xs"
											borderRadius="999px"
											sx={{ "& > div": { background: meterPercent <= 20 ? "#E53E3E" : "#475BB2" } }}
										/>
									</Box>
								)}
							</Box>
						</Flex>

						<Flex direction="column" flex="1" minW="0" bg="#F0F0F1">
							{"empty" === stage && (
								<Flex flex="1" direction="column" align="center" justify="center" gap="10px" color="#8E98A2">
									<Flex w="64px" h="64px" borderRadius="50%" bg="#E9EBF1" align="center" justify="center">
										<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#A7AAB5" strokeWidth="1.8" aria-hidden="true">
											<rect x="4" y="3" width="16" height="18" rx="2" />
											<path d="M8 8h8M8 12h8M8 16h5" />
										</svg>
									</Flex>
									<Text m="0" fontSize="14px">
										{__("Your form preview appears here", "user-registration")}
									</Text>
									<Box mt="28px" maxW="640px" textAlign="center">
										<Text m="0 0 10px" fontSize="13px" fontWeight="600" color="#26262E">
											{__("Try one of these", "user-registration")}
										</Text>
										<Flex wrap="wrap" justify="center" gap="8px">
											{IDEAS.map(([title, text]) => (
												<Button
													key={title}
													size="sm"
													variant="outline"
													borderRadius="50px"
													color="#4D4D4D"
													bg="#FFFFFF"
													title={text}
													onClick={() => setPrompt(text)}
													_hover={{ color: "#4D4D4D", bg: "#EFEFEF" }}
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
												_hover={{ color: "#4D4D4D", bg: "#EFEFEF" }}
												leftIcon={<SparkIcon size={14} />}
												onClick={surprise}
											>
												{__("Surprise me", "user-registration")}
											</Button>
										</Flex>
									</Box>
								</Flex>
							)}
							{"working" === stage && (
								<Flex flex="1" direction="column" align="center" justify="center" gap="14px">
									<Spinner size="lg" color="#475BB2" thickness="4px" />
									<Text m="0" fontSize="15px" fontWeight="600" color="#26262E">
										{__("Building your form...", "user-registration")}
									</Text>
									<Text m="0" fontSize="13px" color="gray.600">
										{__("This usually takes a few seconds.", "user-registration")}
									</Text>
								</Flex>
							)}
							{"ready" === stage && form && (
								<>
									<Flex align="center" gap="10px" p="14px 56px 14px 24px" bg="white" borderBottom="1px solid #e1e1e1">
										<Text m="0" fontSize="14px" fontWeight="600" color="#26262E">
											{__("Preview", "user-registration")}
										</Text>
										<Badge colorScheme="orange" borderRadius="4px" fontSize="12px" p="2px 6px" textTransform="capitalize">
											{__("Not saved yet", "user-registration")}
										</Badge>
										<Flex ml="auto" gap="8px">
											<Button size="sm" variant="outline" color="#4D4D4D" bg="#FFFFFF" _hover={{ color: "#4D4D4D", bg: "#EFEFEF" }} onClick={() => (hasChanges ? setConfirm("reset") : handleStartOver())} isDisabled={isCreating || busy}>
												{__("Start over", "user-registration")}
											</Button>
											<Button size="sm" bg="#475BB2" color="white" _hover={{ bg: "#4153A2" }} onClick={handleApprove} isLoading={isCreating} isDisabled={busy}>
												{__("Approve and create draft", "user-registration")}
											</Button>
										</Flex>
									</Flex>
									<Box flex="1" minH="0" overflowY="auto" p="24px" opacity={busy ? 0.5 : 1} transition="opacity .2s">
										<Box maxW="760px" mx="auto" bg="white" borderRadius="4px" p="28px" border="1px solid #e1e1e1" userSelect="none">
											<Text mb="18px" mt="0" fontSize="22px" fontWeight="600" color="#26262E">
												{form.form_title}
											</Text>
											<VStack align="stretch" spacing="16px">
												{form.fields.some((field) => "right" === field.column) ? (
													<Flex gap="24px" align="flex-start">
														<VStack align="stretch" spacing="16px" flex="1" minW="0">
															{form.fields
																.filter((field) => "right" !== field.column)
																.map((field, index) => (
																	<PreviewField
																		key={index}
																		field={field}
																		selected={selectedField === field.label}
																		onSelect={() => setSelectedField(selectedField === field.label ? null : field.label)}
																		onAsk={() => {
																			setFocusField(field.label);
																			setTimeout(() => promptRef.current && promptRef.current.focus(), 0);
																		}}
																	/>
																))}
														</VStack>
														<VStack align="stretch" spacing="16px" flex="1" minW="0">
															{form.fields
																.filter((field) => "right" === field.column)
																.map((field, index) => (
																	<PreviewField
																		key={index}
																		field={field}
																		selected={selectedField === field.label}
																		onSelect={() => setSelectedField(selectedField === field.label ? null : field.label)}
																		onAsk={() => {
																			setFocusField(field.label);
																			setTimeout(() => promptRef.current && promptRef.current.focus(), 0);
																		}}
																	/>
																))}
														</VStack>
													</Flex>
												) : (
													form.fields.map((field, index) => (
														<PreviewField
																		key={index}
																		field={field}
																		selected={selectedField === field.label}
																		onSelect={() => setSelectedField(selectedField === field.label ? null : field.label)}
																		onAsk={() => {
																			setFocusField(field.label);
																			setTimeout(() => promptRef.current && promptRef.current.focus(), 0);
																		}}
																	/>
													))
												)}
												<Box alignSelf="flex-start" p="10px 24px" borderRadius="4px" bg="#475BB2" color="white" fontSize="14px" fontWeight="500">
													{__("Register", "user-registration")}
												</Box>
											</VStack>
										</Box>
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
						<AlertDialogHeader padding="0px" fontSize="20px" lineHeight="28px" color="#26262E">
							{"close" === confirm
								? __("Close without creating?", "user-registration")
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
						</AlertDialogBody>
						<AlertDialogFooter padding="0px" marginTop="20px" gap="8px">
							<Button ref={cancelRef} variant="ghost" border="1px solid #DFDFDF" onClick={() => setConfirm(null)}>
								{"close" === confirm
									? __("Keep editing", "user-registration")
									: __("Keep my changes", "user-registration")}
							</Button>
							<Button
								bg="#475BB2"
								color="#FFFFFF"
								_hover={{ bg: "#4153A2" }}
								onClick={"close" === confirm ? handleClose : handleStartOver}
							>
								{"close" === confirm
									? __("Yes, close", "user-registration")
									: __("Yes, start over", "user-registration")}
							</Button>
						</AlertDialogFooter>
					</AlertDialogContent>
				</AlertDialogOverlay>
			</AlertDialog>
		</>
	);
};

export default AiGenerate;
