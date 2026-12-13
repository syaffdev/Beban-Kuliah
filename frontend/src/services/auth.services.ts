import api from "./api";
import type { AuthResponse, LoginPayload, LogoutResponse, RegisterPayload, RegisterResponse } from "../types/auth.types";

export const authService = {
    async register(payload: RegisterPayload) {
        const response = await api.post<RegisterResponse>(
            "/auth/register", payload
        );
        return response.data;
    },
    async login(payload: LoginPayload) {
        const response = await api.post<AuthResponse>(
            "/auth/login", payload
        );
        return response.data;
    },
    async logout() {
        const response = await api.post<LogoutResponse>("/auth/logout");
        return response.data;
    }
}