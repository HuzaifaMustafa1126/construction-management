import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"; import { useAuth } from "../../auth/context/AuthContext"; import { materialsApi } from "../api/materialsApi";
export function useMaterialKeys(){const {user}=useAuth();const root=["materials",user?.company?.id,user?.id];return{root,list:(p)=>[...root,"list",p],detail:(id)=>[...root,"detail",String(id)],lookups:[...root,"lookups"]};}
export function useMaterials(params, enabled = true) {
  const keys = useMaterialKeys();
  return useQuery({ queryKey: keys.list(params), queryFn: ({ signal }) => materialsApi.list(params, signal), enabled, retry: false });
}
export function useActiveMaterialUnits(enabled) {
  const keys = useMaterialKeys();
  return useQuery({
    queryKey: [...keys.root, "active-report-units"], enabled, retry: false,
    queryFn: async ({ signal }) => {
      const first = await materialsApi.units({ page: 1 }, signal);
      const units = [...first.data];
      for (let page = 2; page <= first.meta.last_page; page += 1) {
        const result = await materialsApi.units({ page }, signal);
        units.push(...result.data);
      }
      return units;
    },
  });
} export function useMaterial(id){const k=useMaterialKeys();return useQuery({queryKey:k.detail(id),queryFn:()=>materialsApi.get(id),enabled:!!id,retry:false});} export function useMaterialLookups(){const k=useMaterialKeys();return useQuery({queryKey:k.lookups,queryFn:async()=>{const[c,u]=await Promise.all([materialsApi.categories(),materialsApi.units()]);return{categories:c.data||c,units:u.data||u};}});} export function useMaterialMutation(action){const c=useQueryClient();const k=useMaterialKeys();return useMutation({mutationFn:action,onSuccess:()=>{c.invalidateQueries({queryKey:k.root});c.invalidateQueries({queryKey:["inventory"]});c.invalidateQueries({queryKey:["dashboard"]});}});}
