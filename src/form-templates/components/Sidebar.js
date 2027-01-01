import React, { useState, useCallback } from "react";
import {
	Box,
	VStack,
	HStack,
	Text,
	Spacer,
	Input,
	InputLeftElement,
	InputGroup,
	Badge,
	CardHeader,
	CardFooter,
	Button,
	Card,
	Heading
} from "@chakra-ui/react";
import { IoSearchOutline } from "react-icons/io5";
import debounce from "lodash.debounce";
import { __ } from "@wordpress/i18n";
import AiGenerate from "./AiGenerate";

const Sidebar = React.memo(
	({ categories, selectedCategory, onCategorySelect, onSearchChange }) => {
		const [searchTerm, setSearchTerm] = useState("");

		const debouncedSearchChange = useCallback(
			debounce((value) => {
				onSearchChange(value);
			}, 300),
			[onSearchChange]
		);

		const handleSearchChange = (e) => {
			const value = e.target.value;
			setSearchTerm(value);
			debouncedSearchChange(value);
		};

		const favorites = categories.find((cat) => cat.name === "Favorites");

		const orderedCategories =
			favorites && favorites.count > 0
				? [
						favorites,
						...categories.filter((cat) => cat.name !== "Favorites")
				  ]
				: categories;

		return (
			<Box>
				<InputGroup mb="26px">
					<InputLeftElement
						pointerEvents="none"
						padding="0px 0px 0px 8px"
					>
						<IoSearchOutline
							style={{ width: "18px", height: "18px" }}
							color="#737373"
						/>
					</InputLeftElement>
					<Input
						placeholder={__(
							"Search Templates",
							"user-registration"
						)}
						value={searchTerm}
						onChange={handleSearchChange}
						minHeight={"38px"}
						border={"1px solid #e1e1e1"}
						fontSize="14px"
						fontWeight="400"
						lineHeight="24px"
						color="#383838"
						borderRadius="4px"
						_focus={{
							borderColor: "#475bb2",
							outline: "none",
							boxShadow: "none"
						}}
						_placeholder={{
							color: "#737373"
						}}
					/>
				</InputGroup>

				<VStack align="stretch" gap="2px">
					{orderedCategories.map((category) => (
						<HStack
							key={category.name}
							p="12px"
							_hover={{
								bg: "#EDEFF7",
								color: "#475bb2",
								"& > .badge": {
									bg:
										selectedCategory === category.name
											? "#FFFFFF"
											: "#FFFFFF"
								}
							}}
							borderRadius="md"
							cursor="pointer"
							bg={
								selectedCategory === category.name
									? "#EDEFF7"
									: "transparent"
							}
							onClick={() => onCategorySelect(category.name)}
							justifyContent="space-between"
						>
							<Text
								color={
									selectedCategory === category.name
										? "#475bb2"
										: ""
								}
								fontWeight="500"
								margin="0px"
								fontSize="16px"
								lineHeight="20px"
								alignItems="center"
							>
								{category.name}
							</Text>
							<Badge
								className="badge"
								display="flex"
								alignItems="center"
								justifyContent="center"
								width="32px"
								height="32px"
								padding="6px"
								borderRadius="8px"
								gap="10px"
								color={
									selectedCategory === category.name
										? "#475bb2"
										: ""
								}
								bg={
									selectedCategory === category.name
										? "white"
										: "#F2F2F2"
								}
							>
								{category.count}
							</Badge>
						</HStack>
					))}
					<Card
						align="center"
						background="linear-gradient(70deg, #475bb2, #94A7E7B2)"
						padding="40px 24px"
						marginTop="26px"
					>
						<CardHeader padding="0px">
							<Heading
								fontSize="18px"
								color="#ffffff"
								lineHeight="28px"
								padding="0px 20px"
								textAlign="center"
							>
								{__(
									"Can't Find The Form Template You Need?",
									"user-registration"
								)}
							</Heading>
							<Text
								m="10px 0 0"
								fontSize="13px"
								color="#ffffff"
								lineHeight="20px"
								textAlign="center"
							>
								{__(
									"Describe your form and let AI build it for you.",
									"user-registration"
								)}
							</Text>
						</CardHeader>
						<CardFooter padding="0" width="100%" flexDirection="column" gap="10px" mt="18px">
							<Button
								backgroundColor="#FFFFFF"
								color="#475bb2"
								padding="12px 10px"
								borderRadius="4px"
								width="inherit"
								fontWeight="500"
								leftIcon={
									<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
										<path d="M12 2l2.2 6.3L20.5 10l-6.3 2.2L12 18.5l-2.2-6.3L3.5 10l6.3-1.7z" />
										<path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z" />
									</svg>
								}
								_hover={{
									backgroundColor: "#475BB2",
									color: "white !important"
								}}
								onClick={() =>
									window.dispatchEvent(new Event("ur-ai-generate-open"))
								}
							>
								{__("Generate with AI", "user-registration")}
							</Button>
							<a
								href="https://wpuserregistration.com/request-template"
								target="_blank"
								rel="noopener noreferrer"
								style={{ width: "inherit" }}
							>
								<Button
									backgroundColor="transparent"
									color="#FFFFFF"
									border="1px solid #FFFFFF"
									padding="12px 10px"
									borderRadius="4px"
									width="inherit"
									fontWeight="500"
									_hover={{
										backgroundColor: "#FFFFFF",
										color: "#475bb2 !important"
									}}
								>
									{__(
										"Request Template",
										"user-registration"
									)}
								</Button>
							</a>
						</CardFooter>
						<AiGenerate asTile={false} />
					</Card>
				</VStack>
			</Box>
		);
	}
);

export default Sidebar;
